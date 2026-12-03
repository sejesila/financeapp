<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Borrower;
use App\Models\Category;
use App\Models\LoanGiven;
use App\Models\LoanGivenPayment;
use App\Models\Referrer;
use App\Models\ReferrerRecovery;
use App\Models\Transaction;
use App\Services\LoanBookStatsService;
use App\Services\TransactionService;
use Carbon\Carbon;
use Exception;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class LoanGivenController extends Controller implements HasMiddleware
{
    use AuthorizesRequests;
    // Referrer whose repayments get a pre-filled amount and float account.
    private const AUTOFILL_REFERRER_ID = 1;
    private const AUTOFILL_DEFAULT_RATE = 15.0;

    public function __construct(protected TransactionService $transactionService)
    {
    }

    public static function middleware(): array
    {
        return ['auth'];
    }

    // ── index ─────────────────────────────────────────────────────────────────

    public function index(Request $request)
    {
        try {
            $this->authorize('viewAny', LoanGiven::class);

            $filter     = $request->input('filter', 'active');
            $period = $request->input('period');
            $startDate = $request->input('start_date');
            $endDate = $request->input('end_date');

            $minYear = LoanGiven::where('user_id', Auth::id())->min(DB::raw('YEAR(disbursed_date)')) ?? date('Y');
            $maxYear = date('Y');

            $sort = $request->input('sort', 'date_desc');
            $referrerId = $request->input('referrer_id');

            $activeLoansQuery = LoanGiven::with(['account', 'payments', 'referrer'])
                ->where('user_id', Auth::id())
                ->where('status', 'active');

            if ($referrerId) {
                $activeLoansQuery->where('referrer_id', $referrerId);
            }

            match ($sort) {
                'referrer' => $activeLoansQuery
                    ->leftJoin('referrers', 'loans_given.referrer_id', '=', 'referrers.id')
                    ->orderByRaw('referrers.name IS NULL')
                    ->orderBy('referrers.name')
                    ->orderBy('loans_given.disbursed_date', 'desc')
                    ->orderBy('loans_given.created_at', 'desc')
                    ->select('loans_given.*'),
                default => $activeLoansQuery
                    ->orderBy('disbursed_date', 'desc')
                    ->orderBy('created_at', 'desc'),
            };

            $activeLoans = $activeLoansQuery->get();

            $referrers = Referrer::where('is_active', true)->orderBy('name')->get();
            $paidLoansQuery = LoanGiven::with(['account', 'payments', 'referrer'])
                ->where('user_id', Auth::id())
                ->where('status', 'paid');

            if ($period) {
                $lastMonth = now()->subMonthNoOverflow();

                match ($period) {
                    'this_month' => $paidLoansQuery->whereMonth('repaid_date', now()->month)->whereYear('repaid_date', now()->year),
                    'last_month' => $paidLoansQuery->whereMonth('repaid_date', $lastMonth->month)->whereYear('repaid_date', $lastMonth->year),
                    'this_year' => $paidLoansQuery->whereYear('repaid_date', now()->year),
                    'last_year' => $paidLoansQuery->whereYear('repaid_date', now()->year - 1),
                    'custom' => $startDate && $endDate
                        ? $paidLoansQuery->whereBetween('repaid_date', [$startDate, $endDate])
                        : null,
                    default => null,
                };
            }

            $paidLoans = $paidLoansQuery->orderBy('repaid_date', 'desc')->orderBy('updated_at', 'desc')->paginate(15)->withQueryString();

            // ── Stats period (independent of the paid-list "period" filter) ───
            $statsPeriod = $request->input('stats_period', 'this_month');

            [$statsStart, $statsEnd, $statsLabel] = LoanBookStatsService::resolvePeriod(
                $statsPeriod,
                $request->input('stats_start'),
                $request->input('stats_end')
            );

            $allLoans = LoanGiven::where('user_id', Auth::id())->get();
            $paidLoansCollection = $allLoans->where('status', 'paid');
            $allPayments = LoanGivenPayment::where('user_id', Auth::id())->get();

            // All the headline numbers (principal, repaid, interest, costs,
            // referrer cut, net interest, yield, rates...) come from the shared
            // service, so the referrer page uses the exact same rules.
            $stats = app(LoanBookStatsService::class)
                ->compute($allLoans, $allPayments, $statsStart, $statsEnd);

            // ── Monthly trend (trailing 12 months, independent of stats period) ───
            // Same interest-recognition rule as the service: payments' interest_portion
            // by payment month, plus any legacy residual on closed loans by closing month.
            $recognizedByLoan = $allPayments
                ->groupBy('loan_given_id')
                ->map(fn($g) => (float)$g->sum('interest_portion'));

            $residualInterest = fn($l) => max(0, (float)$l->interest_amount - ($recognizedByLoan[$l->id] ?? 0));

            $trendStart = now()->startOfMonth()->subMonths(11);
            $monthKey   = fn($date) => Carbon::parse($date)->format('Y-m');

            $disbursedByMonth = $allLoans
                ->filter(fn($l) => $l->disbursed_date && Carbon::parse($l->disbursed_date)->gte($trendStart))
                ->groupBy(fn($l) => $monthKey($l->disbursed_date))
                ->map(fn($g) => $g->sum(fn($l) => $l->original_principal));

            $trendPayments = $allPayments
                ->filter(fn($p) => Carbon::parse($p->payment_date)->gte($trendStart));

            $collectedByMonth = $trendPayments
                ->groupBy(fn($p) => $monthKey($p->payment_date))
                ->map(fn($g) => $g->sum('amount'));

            $paymentInterestByMonth = $trendPayments
                ->groupBy(fn($p) => $monthKey($p->payment_date))
                ->map(fn($g) => $g->sum('interest_portion'));

            $residualInterestByMonth = $paidLoansCollection
                ->filter(fn($l) => $l->repaid_date && Carbon::parse($l->repaid_date)->gte($trendStart))
                ->groupBy(fn($l) => $monthKey($l->repaid_date))
                ->map(fn($g) => $g->sum($residualInterest));

            $monthlyTrend = ['labels' => [], 'disbursed' => [], 'collected' => [], 'interest' => []];

            foreach (range(0, 11) as $i) {
                $m   = $trendStart->copy()->addMonths($i);
                $key = $m->format('Y-m');

                $monthlyTrend['labels'][]    = $m->format('M y');
                $monthlyTrend['disbursed'][] = round((float)($disbursedByMonth[$key] ?? 0), 2);
                $monthlyTrend['collected'][] = round((float)($collectedByMonth[$key] ?? 0), 2);
                $monthlyTrend['interest'][]  = round((float)(($paymentInterestByMonth[$key] ?? 0) + ($residualInterestByMonth[$key] ?? 0)), 2);
            }

            $accounts = Account::where('user_id', Auth::id())
                ->where('is_active', true)
                ->orderBy('name')
                ->get();

            return view('loans-given.index', compact(
                'activeLoans', 'paidLoans', 'filter', 'period', 'sort', 'referrerId', 'referrers',
                'startDate', 'endDate', 'minYear', 'maxYear', 'accounts',
                'statsPeriod', 'statsStart', 'statsEnd', 'statsLabel', 'monthlyTrend'
            ))->with($stats);

        } catch (ValidationException|AuthorizationException $e) {
            // Let Laravel's normal handling take over (redirect-with-errors / 403).
            throw $e;
        } catch (Throwable $e) {
            Log::error('LoanGivenController@index failed', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return back()->with('error', 'Failed to load loans: ' . $e->getMessage());
        }
    }

    // ── create ────────────────────────────────────────────────────────────────
    public function create()
    {
        try {
            $this->authorize('create', LoanGiven::class);

            $accounts = Account::where('user_id', Auth::id())
                ->where('is_active', true)
                ->orderBy('name')
                ->get()
                ->filter(fn ($a) => (float) $a->current_balance > 100)
                ->values();

            $referrers = Referrer::where('is_active', true)
                ->orderBy('name')
                ->get();

            $sendMoneyTiers = $this->transactionService->mpesaSendMoneyTiers();

            // IDs of accounts whose fee is mandatory + auto-filled (single source of truth for the form).
            $feeRequiredAccountIds = $accounts
                ->filter(fn($a) => $this->feeIsMandatory($a))
                ->pluck('id')
                ->values();

            return view('loans-given.create', compact('accounts', 'referrers', 'sendMoneyTiers', 'feeRequiredAccountIds'));

        } catch (ValidationException|AuthorizationException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::error('LoanGivenController@create failed', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return redirect()->route('loans-given.index')->with('error', 'Could not open the new loan form: ' . $e->getMessage());
        }
    }


    // ── store ─────────────────────────────────────────────────────────────────

    public function store(Request $request)
    {
        try {
            $this->authorize('create', LoanGiven::class);

            $validated = $request->validate([
                'borrower_name' => 'required|string|max:255',
                'borrower_contact' => 'nullable|string|max:255',
                'account_id' => 'required|exists:accounts,id',
                'principal_amount' => 'required|numeric|min:1',
                'transaction_cost' => 'nullable|numeric|min:0',
                'disbursed_date' => 'required|date',
                'due_date' => 'nullable|date|after:disbursed_date',
                'notes' => 'nullable|string',
                'referrer_id' => 'nullable|exists:referrers,id',
                'referrer_share_percentage' => 'nullable|numeric|min:0|max:100',
                'interest_rate' => 'nullable|numeric|min:0|max:1000',
            ]);

            $referrerSharePercentage = null;
            $expectedInterestRate = $validated['interest_rate'] ?? null;

            if (!empty($validated['referrer_id'])) {
                $referrer = Referrer::where('is_active', true)->findOrFail($validated['referrer_id']);
                $this->authorize('view', $referrer);
                $referrerSharePercentage = $validated['referrer_share_percentage'] ?? $referrer->default_share_percentage;

                if ($expectedInterestRate === null) {
                    $expectedInterestRate = $referrer->default_interest_rate;
                }
            }

            $account = Account::withoutGlobalScopes()->findOrFail($validated['account_id']);
            $this->authorize('view', $account);

            $principalAmount = (float)$validated['principal_amount'];
            $disbursedDate = Carbon::parse($validated['disbursed_date']);

            $expectedInterestAmount = $expectedInterestRate !== null
                ? round($principalAmount * ((float)$expectedInterestRate / 100), 2)
                : 0;

            // ── Build the disbursement payload and settle the fee up front ────────
            $loanCategory = $this->firstOrCreateCategory('Friend Loan Given', 'expense');

            $transactionData = [
                'account_id' => $validated['account_id'],
                'category_id' => $loanCategory->id,
                'amount' => $principalAmount,
                'date' => $disbursedDate,
                'description' => "Loan disbursed to {$validated['borrower_name']}",
            ];

            // Fee rules:
            //  - user typed something (including 0)  -> use exactly that
            //  - blank on a mandatory-fee account (M-Pesa / Phides') -> auto tier fee
            //  - blank on anything else (bank, cash, Airtel) -> pass nothing; the service decides
            if ($request->filled('transaction_cost')) {
                $transactionData['manual_fee'] = (float)$validated['transaction_cost'];
            } elseif ($this->feeIsMandatory($account)) {
                $transactionData['manual_fee'] = $this->transactionService->mpesaSendMoneyFee($principalAmount);
            }

            // ── Balance pre-check BEFORE any insert, so a rejection burns no loan ID ──
            // Same rule createTransaction() enforces, evaluated early. The service still
            // re-checks under a row lock, so this is a guard, not a replacement.
            $fee = $this->transactionService->estimateFee($transactionData, $account, $loanCategory);
            $required = $principalAmount + $fee;

            if (round($required * 100) > round((float)$account->current_balance * 100)) {
                throw ValidationException::withMessages([
                    'principal_amount' => "Insufficient balance in {$account->name}. "
                        . "Available: " . number_format($account->current_balance, 2) . ", "
                        . "required: " . number_format($required, 2)
                        . ($fee > 0 ? " (principal + " . number_format($fee, 2) . " fee)." : "."),
                ]);
            }

            DB::beginTransaction();

            try {
                $dueDate = ($validated['due_date'] ?? null)
                    ? Carbon::parse($validated['due_date'])
                    : $disbursedDate->copy()->addDays(30);
                $borrower = Borrower::resolve($validated['borrower_name'], $validated['borrower_contact'] ?? null);

                $loan = LoanGiven::create([
                    'user_id' => Auth::id(),
                    'borrower_id' => $borrower->id,
                    'account_id' => $validated['account_id'],
                    'borrower_name' => $validated['borrower_name'],
                    'borrower_contact' => $validated['borrower_contact'] ?? null,
                    'principal_amount' => $principalAmount,
                    'balance' => $principalAmount,
                    'disbursed_date' => $disbursedDate,
                    'due_date' => $dueDate,
                    'status' => 'active',
                    'notes' => $validated['notes'] ?? null,
                    'referrer_id' => $validated['referrer_id'] ?? null,
                    'referrer_share_percentage' => $referrerSharePercentage,
                    'expected_interest_rate' => $expectedInterestRate,
                    'expected_interest_amount' => $expectedInterestAmount,
                ]);

                $transaction = $this->transactionService->createTransaction($transactionData);

                // Direct link so destroy() never has to guess which transaction to remove.
                $loan->disbursement_transaction_id = $transaction->id;
                $loan->save();

                DB::commit();
                $account->refresh();

                $message = "Loan of " . number_format($principalAmount, 0) . " to {$validated['borrower_name']} recorded. "
                    . "Interest isn't set upfront — when you record repayments and close the loan out, "
                    . "the rate is calculated automatically from what actually comes back. "
                    . "Due on " . $dueDate->format('M d, Y') . ".";

                if ($transaction->feeTransaction) {
                    $message .= " Transaction fee of " . number_format($transaction->feeTransaction->amount, 0)
                        . " recorded separately as an expense — it won't count toward what {$validated['borrower_name']} owes.";
                }

                if (!empty($validated['referrer_id']) && $referrerSharePercentage !== null) {
                    $message .= " Referrer share on eventual interest: " . number_format($referrerSharePercentage, 1) . "%.";
                }

                if ($expectedInterestRate !== null) {
                    $message .= " Expected interest at " . number_format($expectedInterestRate, 1) . "%: "
                        . number_format($expectedInterestAmount, 0) . " (total expected: "
                        . number_format($principalAmount + $expectedInterestAmount, 0) . ").";
                }

                return redirect()->route('loans-given.show', $loan->id)->with('success', $message);

            } catch (Throwable $e) {
                DB::rollBack();
                throw $e;
            }

        } catch (ValidationException|AuthorizationException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::error('LoanGivenController@store failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return back()->with('error', 'Failed to record loan: ' . $e->getMessage())->withInput();
        }
    }


    // ── show ──────────────────────────────────────────────────────────────────

    private function firstOrCreateCategory(string $name, string $type): Category
    {
        $validTypes = ['income', 'expense', 'liability'];

        if (!in_array($type, $validTypes)) {
            $type = 'expense';
        }

        // Look up by exact name only. 'Loan Interest' must never be conflated
        // with 'Interest'/'Interest Income' — every downstream aggregate
        // (BudgetController::EXCLUDED_LOAN_CATEGORIES, which deliberately does
        // NOT exclude 'Loan Interest' so it shows as its own row; ReportDataService
        // ::NON_SPENDING_CATEGORY_NAMES, which DOES exclude it so it isn't
        // double-counted alongside getLoanGivenInterestIncome()) depends on this
        // category being distinct from savings interest. Falling back to an
        // existing 'Interest' category here silently merges loan-given interest
        // into savings interest everywhere, which is exactly what happened.
        $existing = Category::where('user_id', Auth::id())
            ->where('name', $name)
            ->first();

        if ($existing) {
            return $existing;
        }

        return Category::create([
            'user_id'   => Auth::id(),
            'parent_id' => null,
            'name'      => $name,
            'type'      => $type,
            'is_active' => true,
        ]);
    }
    /**
     * Accounts where the send-money fee is always charged, so the form must
     * auto-fill it and can't leave it blank: M-Pesa accounts and Phides'.
     */
    private function feeIsMandatory(Account $account): bool
    {
        return $account->type === 'mpesa'
            || stripos($account->name, 'phides') !== false;
    }

    // ── payment form ──────────────────────────────────────────────────────────

    public function show(LoanGiven $loanGiven)
    {
        try {
            $this->authorize('view', $loanGiven);

            $loanGiven->load(['account', 'payments', 'referrer']);
            // Pull the fee off the disbursement transaction (if it had one), so
            // the view can show what the disbursement actually cost. This lives
            // wherever every other transaction fee lives — no extra column
            // needed on loan_givens for it.
            $disbursementFee = null;
            if ($loanGiven->disbursement_transaction_id) {
                $disbursementTransaction = Transaction::with('feeTransaction')
                    ->find($loanGiven->disbursement_transaction_id);
                $disbursementFee = $disbursementTransaction?->feeTransaction;
            }

            $today = Carbon::today();

            // diffInDays' sign/rounding behavior varies by Carbon version (some return
            // floats, some flip sign depending on which side you call it from), so we
            // pin it down explicitly: always request the absolute (unsigned) day count,
            // cast to int to drop any fractional part, then apply sign ourselves based
            // on isPast()/isFuture() — which are unambiguous regardless of Carbon version.
            $daysElapsed = (int)$today->diffInDays($loanGiven->disbursed_date->copy()->startOfDay(), true);

            $daysRemaining = null;
            if ($loanGiven->due_date) {
                $dueDate = $loanGiven->due_date->copy()->startOfDay();
                $diff = (int)$today->diffInDays($dueDate, true);
                $daysRemaining = $dueDate->isPast() ? -$diff : ($dueDate->isToday() ? 0 : $diff);
            }

            $isOverdue = $loanGiven->due_date && now()->isAfter($loanGiven->due_date) && $loanGiven->status === 'active';
            $lastPaymentForClose = $loanGiven->status === 'active'
                ? $loanGiven->payments()->with('account')->orderByDesc('payment_date')->orderByDesc('id')->first()
                : null;

            // Purely used to decide whether the "route interest out now"
            // option is worth showing at all — it's optional either way,
            // not a requirement. Leaving it means the interest stays in the
            // float, trackable via the referrer's float reconciliation page.
            $closingLandsInFloat = $loanGiven->status === 'active'
                && $loanGiven->surplus_received > 0
                && $lastPaymentForClose && $lastPaymentForClose->account && $lastPaymentForClose->account->type === 'referrer_float';

            $interestDestinationAccounts = $closingLandsInFloat
                ? Account::where('user_id', Auth::id())->where('is_active', true)->whereIn('type', ['mpesa', 'bank', 'cash'])->orderBy('name')->get()
                : collect();
            // Real interest already recognized on an active loan, from rollover
            // payments' interest_portion — same source as the referrer page and
            // the index dashboard. Null once the loan is closed, since the
            // "Interest" row already shows the final interest_amount then.
            $interestSoFar = $loanGiven->status === 'active'
                ? $loanGiven->payments->sum('interest_portion')
                : null;

            // Referrer's cut is only meaningful once there's an actual interest
            // amount to split — before that (active loan) we just show the %.
            // Live commission figures from the payments, so they also work on active loans.
            $referrerAccrued = (float) $loanGiven->payments->sum('referrer_commission');
            $referrerKept    = (float) $loanGiven->payments->where('referrer_commission_kept', true)->sum('referrer_commission');
            $referrerPaid    = (float) $loanGiven->payments->whereNotNull('referrer_payout_id')->sum('referrer_commission');
            $referrerUnpaid  = (float) $loanGiven->payments
                ->whereNull('referrer_payout_id')
                ->where('referrer_commission_kept', false)
                ->sum('referrer_commission');

            // Kept so the existing view keeps working: "what's still owed to her".
            $referrerPayout = $referrerUnpaid > 0 ? round($referrerUnpaid, 2) : null;

            return view('loans-given.show', compact(
                'loanGiven', 'daysElapsed', 'daysRemaining', 'isOverdue', 'referrerPayout',
                'referrerAccrued', 'referrerKept', 'referrerPaid', 'referrerUnpaid',
                'closingLandsInFloat', 'interestDestinationAccounts', 'disbursementFee', 'interestSoFar'
            ));

        } catch (ValidationException|AuthorizationException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::error('LoanGivenController@show failed', ['loan_given_id' => $loanGiven->id ?? null, 'error' => $e->getMessage()]);
            return redirect()->route('loans-given.index')->with('error', 'Could not open that loan: ' . $e->getMessage());
        }
    }

// ── record payment ────────────────────────────────────────────────────────

    public function paymentForm(LoanGiven $loanGiven)
    {
        try {
            $this->authorize('makePayment', $loanGiven);

            if ($loanGiven->status !== 'active') {
                return back()->with('error', 'Only active loans can receive repayments');
            }

            $accounts = Account::where('user_id', Auth::id())
                ->where('is_active', true)
                ->whereIn('type', ['mpesa', 'bank', 'cash', 'referrer_float'])
                ->orderBy('name')
                ->get();

            $loanGiven->loadMissing('referrer');

            $prefill = null;

            if ((int) $loanGiven->referrer_id === self::AUTOFILL_REFERRER_ID) {
                // The loan's own rate wins; 15% applies when it has none.
                $rate      = (float) ($loanGiven->expected_interest_rate ?? self::AUTOFILL_DEFAULT_RATE);
                $principal = (float) $loanGiven->remaining_principal;
                $interest  = round($principal * $rate / 100);
                $share     = (float) ($loanGiven->referrer_share_percentage ?? 0) / 100;

                $floatAccount = $accounts->first(fn ($a) => $a->type === 'referrer_float'
                    && (int) $a->referrer_id === self::AUTOFILL_REFERRER_ID);

                $prefill = [
                    'account_id' => $floatAccount?->id,
                    'rate'       => $rate,
                    'interest'   => $interest,
                    'full'       => round($principal + $interest, 2),
                    // When the referrer keeps their share before depositing
                    'net'        => round($principal + $interest * (1 - $share), 2),
                ];
            }

            return view('loans-given.payment', compact('loanGiven', 'accounts', 'prefill'));

        } catch (ValidationException|AuthorizationException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::error('LoanGivenController@paymentForm failed', ['loan_given_id' => $loanGiven->id ?? null, 'error' => $e->getMessage()]);
            return redirect()->route('loans-given.show', $loanGiven->id)->with('error', 'Could not open the payment form: ' . $e->getMessage());
        }
    }

    // ── new private helper — add alongside splitInterestOutOfFinalPayment() ────

    public function recordPayment(Request $request, LoanGiven $loanGiven)
    {
        try {
            $this->authorize('makePayment', $loanGiven);

            if ($loanGiven->status !== 'active') {
                return back()->with('error', 'Only active loans can receive repayments');
            }

            $validated = $request->validate([
                'payment_account_id' => 'required|exists:accounts,id',
                'payment_amount' => 'required|numeric|min:0.01',
                'interest_portion' => 'nullable|numeric|min:0|lte:payment_amount',
                'payment_date' => 'required|date|before_or_equal:today',
                'notes' => 'nullable|string',
                'close_loan' => 'nullable|in:1',
                'interest_account_id' => 'nullable|exists:accounts,id',
                'referrer_deducted_before_deposit' => 'nullable|in:1',
            ]);

            DB::beginTransaction();

            try {
                $paymentAmount = (float)$validated['payment_amount'];
                $paymentDate = $validated['payment_date'];
                $paymentAccount = Account::findOrFail($validated['payment_account_id']);
                $isClosing = ($validated['close_loan'] ?? null) === '1';

                // Per-payment: did she keep her share before depositing THIS payment?
                $keptBeforeDeposit = ($validated['referrer_deducted_before_deposit'] ?? null) === '1';

                // Interest is only recognized per-payment on a rollover (non-final)
                // payment. A final close derives the remaining interest from the
                // lifetime surplus (LoanGiven::closeAsRepaid()).
                $interestPortion = $isClosing ? 0.0 : (float)($validated['interest_portion'] ?? 0);

                if ($paymentAccount->user_id !== Auth::id()) {
                    throw new Exception("Unauthorized access to this account.");
                }

                $repaymentCategory = $this->firstOrCreateCategory('Loan Recovery', 'income');

                $transaction = Transaction::create([
                    'user_id' => Auth::id(),
                    'account_id' => $paymentAccount->id,
                    'category_id' => $repaymentCategory->id,
                    'type' => 'income',
                    'description' => "Loan repayment from {$loanGiven->borrower_name}",
                    'amount' => $paymentAmount,
                    'date' => $paymentDate,
                ]);

                $payment = LoanGivenPayment::create([
                    'user_id' => Auth::id(),
                    'loan_given_id' => $loanGiven->id,
                    'account_id' => $paymentAccount->id,
                    'amount' => $paymentAmount,
                    'interest_portion' => $interestPortion,
                    'payment_date' => $paymentDate,
                    'transaction_id' => $transaction->id,
                    'notes' => $validated['notes'] ?? null,
                ]);

                $affectedAccountIds = [$paymentAccount->id];

                if ($interestPortion > 0) {
                    $affectedAccountIds = array_merge(
                        $affectedAccountIds,
                        $this->splitInterestFromRolloverPayment($transaction, $interestPortion, $loanGiven, $payment->id)
                    );

                    // Commission accrues the moment the interest is recognised.
                    $payment->syncReferrerCommission($keptBeforeDeposit);
                }

                $loanGiven->updateBalance();

                if (!$isClosing) {
                    $loanGiven->due_date = Carbon::parse($paymentDate)->addDays(30);
                    $loanGiven->recalculateExpectedInterest();
                    $loanGiven->save();
                }

                $closedNow = false;

                if ($isClosing) {
                    $interestAccount = null;

                    if (!empty($validated['interest_account_id'])) {
                        $interestAccount = Account::findOrFail($validated['interest_account_id']);

                        if ($interestAccount->user_id !== Auth::id()) {
                            throw new Exception("Unauthorized access to this account.");
                        }

                        if ($interestAccount->type === 'referrer_float') {
                            throw new Exception("Interest can't be deposited into another referrer float account.");
                        }
                    }

                    $loanGiven->closeAsRepaid($paymentDate);

                    // Only the interest NOT already recognised by earlier payments.
                    $alreadyRecognizedInterest = (float)$loanGiven->payments()
                        ->where('id', '!=', $payment->id)
                        ->sum('interest_portion');

                    $newInterestToRecognize = max(0, (float)$loanGiven->interest_amount - $alreadyRecognizedInterest);

                    if ($newInterestToRecognize > 0) {
                        $affectedAccountIds = array_merge(
                            $affectedAccountIds,
                            $this->splitInterestFromRolloverPayment($transaction, $newInterestToRecognize, $loanGiven, $payment->id)
                        );

                        $payment->interest_portion = round($newInterestToRecognize, 2);
                        $payment->save();
                        $loanGiven->updateBalance();

                        // Commission on the closing interest. Earlier payments already
                        // accrued their own, so nothing is double counted.
                        $payment->syncReferrerCommission($keptBeforeDeposit);
                    }

                    // NOTE: applyReferrerDeduction() is intentionally no longer called.
                    // The "kept" state now lives on each payment.
                    $closedNow = true;
                }

                DB::commit();
                $paymentAccount->updateBalance();

                foreach (array_unique($affectedAccountIds) as $accId) {
                    if ($accId !== $paymentAccount->id) {
                        Account::find($accId)?->updateBalance();
                    }
                }

                $successMessage = "Repayment of " . number_format($paymentAmount, 0) . " from {$loanGiven->borrower_name} recorded into {$paymentAccount->name}!";

                $commissionNote = '';
                if ($loanGiven->referrer_id && (float)$payment->referrer_commission > 0) {
                    $commissionNote = $payment->referrer_commission_kept
                        ? " Referrer kept " . number_format($payment->referrer_commission, 0) . " of this interest before depositing."
                        : " Referrer commission on this interest: " . number_format($payment->referrer_commission, 0) . ".";
                }

                if (!$closedNow) {
                    if ($interestPortion > 0) {
                        $principalPortion = $paymentAmount - $interestPortion;
                        $successMessage .= " " . number_format($interestPortion, 0) . " recorded as interest now, "
                            . "" . number_format($principalPortion, 0) . " reduced the principal — "
                            . "" . number_format($loanGiven->balance, 0) . " remains outstanding."
                            . $commissionNote;
                    } else {
                        $successMessage .= " " . number_format($loanGiven->balance, 0) . " remains outstanding.";
                    }

                    $successMessage .= " Due date moved to " . $loanGiven->due_date->format('M d, Y') . ".";
                }

                if ($closedNow) {
                    $successMessage .= " Loan closed as fully repaid.";
                    if ($loanGiven->interest_amount > 0) {
                        $successMessage .= " Interest earned: " . number_format($loanGiven->interest_amount, 0)
                            . " (" . number_format($loanGiven->interest_rate, 1) . "%).";

                        if ($loanGiven->referrer_id) {
                            $totalCommission = (float)$loanGiven->payments()->sum('referrer_commission');
                            $successMessage .= " Referrer commission across the loan: " . number_format($totalCommission, 0) . "."
                                . $commissionNote;
                        }
                    } else {
                        $successMessage .= " No interest was received above principal.";
                    }
                }

                return redirect()->route('loans-given.show', $loanGiven->id)->with('success', $successMessage);

            } catch (Throwable $e) {
                DB::rollBack();
                throw $e;
            }

        } catch (ValidationException|AuthorizationException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::error('LoanGivenController@recordPayment failed', [
                'loan_given_id' => $loanGiven->id,
                'user_id' => Auth::id(),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return back()->with('error', 'Payment failed: ' . $e->getMessage())->withInput();
        }
    }

    // ── report ────────────────────────────────────────────────────────────────

    /**
     * Carves the interest portion out of a rollover (non-final) payment's
     * transaction, into its own income transaction, the moment the payment is
     * recorded — rather than waiting for the loan to eventually close. Mirrors
     * splitInterestOutOfFinalPayment() but is independent of it: it does NOT
     * touch loan_given.interest_amount / interest_rate, since those remain the
     * final, whole-loan figures that closeAsRepaid() computes once, at the end,
     * from the lifetime total.
     */
    private function splitInterestFromRolloverPayment(Transaction $transaction, float $interestAmount, LoanGiven $loanGiven, int $paymentId): array
    {
        $interestAmount = min($interestAmount, (float)$transaction->amount);
        $remainder = round($transaction->amount - $interestAmount, 2);

        if ($remainder <= 0) {
            $transaction->delete();
        } else {
            $transaction->amount = $remainder;
            $transaction->save();
        }

        $interestCategory = $this->firstOrCreateCategory('Loan Interest', 'income');

        Transaction::create([
            'user_id' => Auth::id(),
            'account_id' => $transaction->account_id,
            'category_id' => $interestCategory->id,
            'type' => 'income',
            'description' => "Interest earned from {$loanGiven->borrower_name}'s loan (rollover payment)",
            'amount' => $interestAmount,
            'date' => $transaction->date,
            'reference_id' => $paymentId,
        ]);

        return [$transaction->account_id];
    }

    // ── close as repaid (standalone action, e.g. from the loan page) ───────────


    // ── mark defaulted / written off ─────────────────────────────────────────

    public function report(Request $request)
    {
        try {
            $this->authorize('viewAny', LoanGiven::class);

            $status = $request->input('status', 'active'); // active | paid | all
            $referrerId = $request->input('referrer_id');

            $query = LoanGiven::with('referrer')
                ->where('user_id', Auth::id());

            if ($status === 'active') {
                $query->where('status', 'active');
            } elseif ($status === 'paid') {
                $query->where('status', 'paid');
            }
            // 'all' => no status filter, includes defaulted/written_off too

            if ($referrerId) {
                $query->where('referrer_id', $referrerId);
            }

            $loans = $query->orderBy('due_date')->get();

            $groupedLoans = $loans
                ->groupBy(fn($loan) => $loan->referrer?->name ?? 'No Referrer')
                ->sortKeys();

            $referrers = Referrer::where('is_active', true)->orderBy('name')->get();

            $grandTotalPrincipal = $loans->sum(fn ($l) => $l->original_principal);
            $grandTotalOutstanding = $loans->sum('outstanding_amount');

            return view('loans-given.report', compact(
                'groupedLoans', 'status', 'referrerId', 'referrers',
                'grandTotalPrincipal', 'grandTotalOutstanding'
            ));

        } catch (ValidationException|AuthorizationException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::error('LoanGivenController@report failed', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return redirect()->route('loans-given.index')->with('error', 'Could not generate report: ' . $e->getMessage());
        }
    }

    // ── update notes ─────────────────────────────────────────────────────────

    public function close(Request $request, LoanGiven $loanGiven)
    {
        try {
            $this->authorize('makePayment', $loanGiven);

            if ($loanGiven->status !== 'active') {
                return back()->with('error', 'Only active loans can be closed as repaid');
            }

            $validated = $request->validate([
                'interest_account_id' => 'nullable|exists:accounts,id',
            ]);

            $interestAccount = null;

            if (!empty($validated['interest_account_id'])) {
                $interestAccount = Account::findOrFail($validated['interest_account_id']);

                if ($interestAccount->user_id !== Auth::id()) {
                    return back()->with('error', 'Unauthorized access to this account.');
                }

                if ($interestAccount->type === 'referrer_float') {
                    return back()->with('error', "Interest can't be deposited into another referrer float account.");
                }
            }

            DB::beginTransaction();

            try {
                $lastPayment = $loanGiven->payments()
                    ->orderByDesc('payment_date')
                    ->orderByDesc('id')
                    ->first();

                $loanGiven->closeAsRepaid($lastPayment?->payment_date);
                $affectedAccountIds = $this->splitInterestOutOfFinalPayment($loanGiven, $interestAccount);
                $loanGiven->updateBalance();

                // splitInterestOutOfFinalPayment() raised the last payment's
                // interest_portion through its own instance, so re-fetch before syncing.
                $closingPayment = $loanGiven->payments()
                    ->orderByDesc('payment_date')
                    ->orderByDesc('id')
                    ->first();

                $closingPayment?->syncReferrerCommission($request->boolean('referrer_deducted_before_deposit'));

                DB::commit();

                foreach ($affectedAccountIds as $accId) {
                    Account::find($accId)?->updateBalance();
                }

                $message = "Loan with {$loanGiven->borrower_name} closed as fully repaid.";
                if ($loanGiven->interest_amount > 0) {
                    $message .= " Interest earned: " . number_format($loanGiven->interest_amount, 0)
                        . " (" . number_format($loanGiven->interest_rate, 1) . "%).";

                    if ($loanGiven->referrer_id) {
                        $totalCommission = (float)$loanGiven->payments()->sum('referrer_commission');
                        $message .= " Referrer commission across the loan: " . number_format($totalCommission, 0) . ".";
                    }
                } else {
                    $message .= " No interest was received above principal.";
                }

                return redirect()->route('loans-given.show', $loanGiven->id)->with('success', $message);

            } catch (Throwable $e) {
                DB::rollBack();
                throw $e;
            }

        } catch (ValidationException|AuthorizationException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::error('LoanGivenController@close failed', [
                'loan_given_id' => $loanGiven->id,
                'error' => $e->getMessage(),
            ]);

            return back()->with('error', 'Failed to close loan: ' . $e->getMessage());
        }
    }
    // ── confirm rollover (from popup on index or show page) ────────────────────

    public function confirmRollover(LoanGiven $loanGiven)
    {
        try {
            $this->authorize('makePayment', $loanGiven);

            if (!$loanGiven->isEligibleForRollover()) {
                return back()->with('error', 'This loan is not currently eligible for rollover.');
            }

            $rolledOver = $loanGiven->processOverdueRollover();

            if (!$rolledOver) {
                return back()->with('error', 'Nothing to roll over.');
            }

            return back()->with('success',
                "Loan for {$loanGiven->borrower_name} rolled over. "
                . "New principal: " . number_format($loanGiven->principal_amount, 0)
                . ", new expected interest: " . number_format($loanGiven->expected_interest_amount, 0)
                . ", new due date: " . $loanGiven->due_date->format('M d, Y') . "."
            );

        } catch (ValidationException|AuthorizationException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::error('LoanGivenController@confirmRollover failed', [
                'loan_given_id' => $loanGiven->id,
                'error' => $e->getMessage(),
            ]);
            return back()->with('error', 'Failed to roll over loan: ' . $e->getMessage());
        }
    }

    // ── destroy ───────────────────────────────────────────────────────────────

    private function splitInterestOutOfFinalPayment(LoanGiven $loanGiven, ?Account $interestAccount = null): array
    {
        $lastPayment = $loanGiven->payments()
            ->with('account')
            ->orderByDesc('payment_date')
            ->orderByDesc('id')
            ->first();

        if (!$lastPayment || !$lastPayment->transaction_id) {
            return [];
        }

        // Same fix already applied in recordPayment()'s closing branch:
        // interest_amount here is the FULL lifetime interest (closeAsRepaid()
        // derives it from lifetime amount_paid), but earlier rollover payments
        // may have already had their own interest_portion split out into their
        // own "Loan Interest" transactions via splitInterestFromRolloverPayment().
        // Only interest NOT already recognized should be carved out here, or it
        // gets double-counted as income.
        $alreadyRecognizedInterest = (float)$loanGiven->payments()
            ->where('id', '!=', $lastPayment->id)
            ->sum('interest_portion');

        $interestAmount = max(0, (float)$loanGiven->interest_amount - $alreadyRecognizedInterest);

        if ($interestAmount <= 0) {
            return [];
        }

        $transaction = Transaction::find($lastPayment->transaction_id);
        if (!$transaction) {
            return [];
        }

        $affectedAccountIds = [$lastPayment->account_id];

        $interestAmount = min($interestAmount, (float)$transaction->amount);
        $remainder = round($transaction->amount - $interestAmount, 2);

        if ($remainder <= 0) {
            $transaction->delete();
        } else {
            $transaction->amount = $remainder;
            $transaction->save();
        }

        $interestCategory = $this->firstOrCreateCategory('Loan Interest', 'income');
        $destinationAccountId = $interestAccount->id ?? $lastPayment->account_id;

        Transaction::create([
            'user_id' => Auth::id(),
            'account_id' => $destinationAccountId,
            'category_id' => $interestCategory->id,
            'type' => 'income',
            'description' => "Interest earned from {$loanGiven->borrower_name}'s loan"
                . ($interestAccount ? " (routed out of {$lastPayment->account->name})" : ''),
            'amount' => $interestAmount,
            'date' => $lastPayment->payment_date,
            'reference_id' => $lastPayment->id,
        ]);

        // Keep the payment's own interest_portion in sync with what was actually
        // carved out of it — see the note below on why this also matters for
        // updateBalance() and reverseInterest().
        $lastPayment->interest_portion = round((float)$lastPayment->interest_portion + $interestAmount, 2);
        $lastPayment->save();

        $affectedAccountIds[] = $destinationAccountId;

        return array_unique($affectedAccountIds);
    }

    // ── private helpers ───────────────────────────────────────────────────────

    public function markStatus(Request $request, LoanGiven $loanGiven)
    {
        try {
            $this->authorize('makePayment', $loanGiven);

            $validated = $request->validate([
                'status'          => 'required|in:defaulted,written_off,active',
                'recovery_amount' => 'nullable|numeric|min:0.01',
            ]);

            if ($loanGiven->status === 'paid') {
                return back()->with('error', 'Cannot change status of a fully paid loan');
            }

            $wasWrittenOff = $loanGiven->status === 'written_off';
            $note = '';

            DB::transaction(function () use ($validated, $loanGiven, $wasWrittenOff, &$note) {
                // Leaving written_off: drop the charge, unless commissions already paid it down.
                if ($wasWrittenOff && $validated['status'] !== 'written_off') {
                    $rec = ReferrerRecovery::where('loan_given_id', $loanGiven->id)->first();
                    if ($rec) {
                        if ((float)$rec->recovered > 0) {
                            throw new Exception('Part of this write-off was already recovered from the referrer\'s commission, so it can\'t be reverted.');
                        }
                        $rec->delete();
                    }
                }

                $loanGiven->status = $validated['status'];
                $loanGiven->save();

                // A written-off referred loan is always recovered from the referrer's commission.
                if ($validated['status'] === 'written_off' && $loanGiven->referrer_id) {

                    // Unrecovered principal: never more than was originally lent,
                    // even if a rollover added interest to the balance.
                    $loss   = round(min((float)$loanGiven->balance, (float)$loanGiven->original_principal), 2);
                    $amount = min($loss, (float)($validated['recovery_amount'] ?? $loss));

                    if ($amount > 0) {
                        ReferrerRecovery::updateOrCreate(
                            ['loan_given_id' => $loanGiven->id],
                            [
                                'user_id'     => Auth::id(),
                                'referrer_id' => $loanGiven->referrer_id,
                                'amount'      => round($amount, 2),
                            ]
                        );
                        $note = ' ' . number_format($amount, 0)
                            . ' will be deducted from ' . $loanGiven->referrer->name
                            . '\'s commission, now and from future payouts until covered.';
                    }
                }
            });

            return redirect()->route('loans-given.show', $loanGiven->id)
                ->with('success', 'Loan status updated to ' . str_replace('_', ' ', $validated['status']) . '.' . $note);

        } catch (ValidationException|AuthorizationException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::error('LoanGivenController@markStatus failed', ['loan_given_id' => $loanGiven->id, 'error' => $e->getMessage()]);
            return back()->with('error', 'Failed to update loan status: ' . $e->getMessage());
        }
    }

    public function updateNotes(Request $request, LoanGiven $loanGiven)
    {
        try {
            $this->authorize('update', $loanGiven);

            $validated = $request->validate([
                'notes' => 'nullable|string',
            ]);

            $loanGiven->notes = $validated['notes'] ?? null;
            $loanGiven->save();

            return redirect()->route('loans-given.show', $loanGiven->id)
                ->with('success', 'Notes updated.');

        } catch (ValidationException|AuthorizationException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::error('LoanGivenController@updateNotes failed', ['loan_given_id' => $loanGiven->id, 'error' => $e->getMessage()]);
            return back()->with('error', 'Failed to update notes: ' . $e->getMessage());
        }
    }

    public function destroy(LoanGiven $loanGiven)
    {
        try {
            $this->authorize('delete', $loanGiven);

            if ($loanGiven->status !== 'active') {
                return back()->with('error', 'Cannot delete non-active loans');
            }

            if ($loanGiven->amount_paid > 0) {
                return back()->with('error', 'Cannot delete loans that have received partial or full repayment');
            }

            DB::beginTransaction();

            try {
                foreach ($loanGiven->payments as $payment) {
                    if ($payment->transaction_id) {
                        Transaction::where('id', $payment->transaction_id)->forceDelete();
                    }
                    $payment->delete();
                }

                if ($loanGiven->disbursement_transaction_id) {
                    $disbursementTransaction = Transaction::find($loanGiven->disbursement_transaction_id);

                    if ($disbursementTransaction) {
                        // The fee transaction (if any) is linked, not automatic —
                        // deleting the loan must clean it up too, or it's left
                        // behind as an orphaned expense with a stale account balance.
                        if ($disbursementTransaction->related_fee_transaction_id) {
                            Transaction::where('id', $disbursementTransaction->related_fee_transaction_id)->forceDelete();
                        }
                        $disbursementTransaction->forceDelete();
                    }
                }

                $loanGiven->delete();
                DB::commit();

                Account::find($loanGiven->account_id)?->updateBalance();

                return redirect()->route('loans-given.index')->with('success', 'Loan deleted successfully');

            } catch (Throwable $e) {
                DB::rollBack();
                throw $e;
            }

        } catch (ValidationException|AuthorizationException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::error('LoanGivenController@destroy failed', ['loan_given_id' => $loanGiven->id, 'error' => $e->getMessage()]);
            return back()->with('error', 'Failed to delete loan: ' . $e->getMessage());
        }
    }

// ── reverse interest transaction ──────────────────────────────────────────────

    public function reverseInterest(Transaction $transaction)
    {
        try {
            if (!in_array($transaction->category->name, ['Interest', 'Loan Interest', 'Interest Income'])) {
                return back()->with('error', 'This transaction is not an interest transaction.');
            }

            // Reversal window: interest can only be undone within 6 hours of being recorded.
            if ($transaction->created_at->diffInMinutes(now()) > 360) {
                return back()->with('error', 'Interest can only be reversed within 6 hours of being recorded.');
            }

            $loanGiven = null;

            if ($transaction->reference_id) {
                $linked = LoanGivenPayment::where('id', $transaction->reference_id)->first();
                if ($linked) {
                    $loanGiven = $linked->loanGiven;
                }
            }

            if (!$loanGiven) {
                $linked = LoanGivenPayment::where('transaction_id', $transaction->id)->first();
                if ($linked) {
                    $loanGiven = $linked->loanGiven;
                }
            }

            if (!$loanGiven) {
                $possibleLoans = LoanGiven::where('user_id', Auth::id())
                    ->where('status', 'paid')
                    ->where('interest_amount', '>', 0)
                    ->whereHas('payments', function ($q) use ($transaction) {
                        $q->whereDate('payment_date', '>=', $transaction->date->copy()->subDays(30))
                            ->whereDate('payment_date', '<=', $transaction->date->copy()->addDays(30));
                    })
                    ->get();

                foreach ($possibleLoans as $loan) {
                    if (abs($loan->interest_amount - $transaction->amount) < 0.01) {
                        $loanGiven = $loan;
                        break;
                    }
                }
            }

            if (!$loanGiven) {
                return back()->with('error', 'Could not find the loan associated with this interest transaction.');
            }

            $this->authorize('view', $loanGiven);

            // Resolve the payment that generated this interest BEFORE the guards,
            // because the guards are now payment-level.
            $payment = $loanGiven->payments()
                ->where(function ($q) use ($transaction) {
                    $q->where('transaction_id', $transaction->id);
                    if ($transaction->reference_id) {
                        $q->orWhere('id', $transaction->reference_id);
                    }
                })
                ->first();

            if (!$payment) {
                $payment = $loanGiven->payments()
                    ->orderByDesc('payment_date')
                    ->orderByDesc('id')
                    ->first();
            }

            if (!$payment) {
                return back()->with('error', 'Could not find the payment that generated this interest.');
            }

            if ($payment->referrer_payout_id) {
                return back()->with('error',
                    "This interest's commission was already paid out (payout #{$payment->referrer_payout_id}), "
                    . "so it can't be reversed. If the payout needs correcting, handle that first."
                );
            }

            if ($payment->referrer_commission_kept) {
                return back()->with('error',
                    'The referrer already kept her share of this interest ('
                    . number_format($payment->referrer_commission, 0)
                    . ') before depositing. Reversing it here wouldn\'t get that money back, so it can no longer be reversed.'
                );
            }

            DB::beginTransaction();

            try {
                // withTrashed(): the original transaction may have been soft-deleted
                // if the entire payment was pure interest.
                $originalTransaction = Transaction::withTrashed()->find($payment->transaction_id);

                if (!$originalTransaction) {
                    throw new Exception('Original payment transaction not found.');
                }

                $interestAmount = (float)$transaction->amount;

                if ($originalTransaction->trashed()) {
                    $originalTransaction->restore();
                    $originalTransaction->amount = $payment->amount;
                    $originalTransaction->save();
                } elseif ($originalTransaction->amount < (float)$payment->amount) {
                    $originalTransaction->amount += $interestAmount;
                    $originalTransaction->save();
                }

                $interestAccountId = $transaction->account_id;
                $transaction->delete();

                $payment->interest_portion = max(0, (float)$payment->interest_portion - $interestAmount);
                $payment->save();

                // Commission shrinks with the interest (frozen automatically if paid out,
                // but we've already blocked that case above).
                $payment->syncReferrerCommission();

                if ($loanGiven->status === 'paid') {
                    $loanGiven->status = 'active';
                    $loanGiven->repaid_date = null;
                    $loanGiven->interest_amount = 0;
                    $loanGiven->interest_rate = 0;
                    $loanGiven->save();
                }

                $loanGiven->updateBalance();

                $interestAccount = Account::find($interestAccountId);
                $interestAccount?->updateBalance();

                if ($originalTransaction->account_id !== $interestAccountId) {
                    Account::find($originalTransaction->account_id)?->updateBalance();
                }

                if ($interestAccount) {
                    Cache::forget("account.{$interestAccount->id}.stats");
                }
                Cache::forget("account.{$originalTransaction->account_id}.stats");

                DB::commit();

                return redirect()->route('loans-given.show', $loanGiven->id)
                    ->with('success', 'Interest transaction of ' . number_format($interestAmount, 0) . ' has been reversed. The loan has been recalculated.');

            } catch (Throwable $e) {
                DB::rollBack();
                throw $e;
            }

        } catch (ValidationException|AuthorizationException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::error('LoanGivenController@reverseInterest failed', [
                'transaction_id' => $transaction->id ?? null,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return back()->with('error', 'Failed to reverse interest: ' . $e->getMessage());
        }
    }
}
