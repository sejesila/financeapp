<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Loan;
use App\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class BudgetController extends Controller
{
    /**
     * A withdrawal from savings that gets re-deposited back into savings
     * (through the same intermediate wallet) within this many days is
     * treated as a reversal, not real spending — same 8-day window used
     * for the salary→savings reversal check in ReportDataService, for
     * consistency across the app.
     */
    private const SAVINGS_REVERSAL_WINDOW_DAYS = 8;

    /**
     * For the 50/30/20 card's Savings figure specifically: a transfer into
     * the Etica savings account only counts as "savings" if it lands within
     * this many hours of a salary transaction. This is a narrower, simpler
     * definition than ReportDataService::getSalarySavingsRate()'s own
     * SALARY_TO_SAVINGS_WINDOW_HOURS (72 hours, plus an 8-day reversal-
     * netting check) — that method feeds the monthly/annual PDF report and
     * is deliberately stricter; this one is a lighter at-a-glance check for
     * the budget page and intentionally does not net out later withdrawals.
     */
    private const SALARY_TO_SAVINGS_WINDOW_HOURS = 48;

    /**
     * Loan principal movements are never real income/expense — lending money
     * converts cash into a receivable, and getting it back converts the
     * receivable back into cash. Only interest (a separate, dedicated
     * category — see LoanGivenController::splitInterestOutOfFinalPayment)
     * is real profit and is allowed to show under Income.
     */
    private const EXCLUDED_LOAN_CATEGORIES = [
        'Loan Disbursement', 'Loan Receipt', 'Balance Adjustment',
        'Friend Loan Given', 'Loan Recovery',
        // 'Loan Interest' intentionally NOT excluded here — Budget is the one
        // view that shows every real income/expense category unfiltered, with
        // no separate "Interest Income" card the way Reports/PDF reports have.
        // Excluding it would make closed loan-given interest invisible on
        // this page entirely, not just move it elsewhere. See LoanGivenTest
        // > 'excludes principal recovery but includes Loan Interest as real
        // income once closed' for the asserted behavior.
    ];
    private const EXCLUDED_ROLLING_FUND_CATEGORIES = [
        'Rolling Funds',
    ];

    /**
     * Expense categories that count as "Wants" under the 50/30/20 rule. Any
     * expense category NOT listed here defaults to "Needs" — see
     * calculate503020Breakdown() below. Fare, Airtime & Data, Rent,
     * Groceries, School Fees & Supplies, Electricity, Cooking Gas, and
     * Transaction Fees are deliberately NOT here (they're Needs, via the
     * default). This is intentionally a hardcoded list for now (same
     * pattern as EXCLUDED_LOAN_CATEGORIES above) rather than a
     * categories.budget_group column, so the buckets can be tuned here
     * without a migration while the numbers get validated against real
     * data.
     */
    private const WANTS_CATEGORY_NAMES = [
        'Family',
        'Other Expenses',
        'Bike Commute',
        'Clothing',
        'Loan Repayment',
    ];
    private const LENDING_COST_CATEGORY_NAMES = ['Loan Transaction Fees'];

    public function index(Request $request, $year = null)
    {
        $year = $year ?? date('Y');
        $currentMonth = (int) date('n');

        // Calculate dynamic year range based on actual data
        $minYear = Transaction::where('user_id', Auth::id())
            ->min(DB::raw('YEAR(COALESCE(period_date, date))'));
        $minYear = $minYear ?? date('Y');
        $maxYear = date('Y') + 1;

        $incomeCategories = Category::where('user_id', Auth::id())
            ->where('type', 'income')
            ->whereNotIn('name', array_merge(self::EXCLUDED_LOAN_CATEGORIES, self::EXCLUDED_ROLLING_FUND_CATEGORIES))
            ->orderBy('name')
            ->get();

        $expenseCategories = Category::where('user_id', Auth::id())
            ->where('type', 'expense')
            ->whereNotIn('name', array_merge(self::EXCLUDED_LOAN_CATEGORIES, self::EXCLUDED_ROLLING_FUND_CATEGORIES))
            ->orderBy('name')
            ->get();

        // Load budgets for the year
        $budgets = Budget::where('user_id', Auth::id())
            ->where('year', $year)
            ->get()
            ->keyBy(function ($b) {
                return $b->category_id . '-' . $b->month;
            });

        // Compute actual totals excluding client fund transactions
        $actualsQuery = Transaction::query()
            ->selectRaw('category_id, MONTH(COALESCE(period_date, date)) as month, SUM(amount) as total')
            ->where('user_id', Auth::id())
            ->whereYear(DB::raw('COALESCE(period_date, date)'), $year)
            ->where(function ($q) {
                $q->where(function ($q2) {
                    $q2->where('payment_method', '!=', 'Client Fund')
                        ->where('payment_method', '!=', 'Client Commission')
                        ->orWhereNull('payment_method');
                })
                    ->orWhereExists(function ($query) {
                        $query->select(DB::raw(1))
                            ->from('categories')
                            ->whereColumn('categories.id', 'transactions.category_id')
                            ->where('categories.type', 'income')
                            ->where('transactions.payment_method', 'Client Commission');
                    });
            })
            // NEW: an 'Interest' transaction only counts if it's on an active savings account
            ->where(function ($q) {
                $q->whereDoesntHave('category', fn($c) => $c->where('name', 'Interest'))
                    ->orWhereHas('account', fn($a) => $a->where('type', 'savings')->where('is_active', true));
            })
            ->whereHas('category', function ($q) {
                $q->whereIn('type', ['income', 'expense'])
                    ->whereNotIn('name', array_merge(
                        self::EXCLUDED_LOAN_CATEGORIES,
                        self::EXCLUDED_ROLLING_FUND_CATEGORIES,
                        ['Client Funds']
                    ));
            })
            ->groupBy('category_id', DB::raw('MONTH(COALESCE(period_date, date))'))
            ->get();

        // Convert to lookup: [category_id][month] => total
        $actuals = [];
        foreach ($actualsQuery as $row) {
            $actuals[$row->category_id][$row->month] = (float)$row->total;
        }

        // Calculate yearly totals for income categories
        $incomeCategories = $incomeCategories->map(function ($category) use ($actuals, $budgets) {
            $yearlyTotal = 0;
            $yearlyBudget = 0;
            for ($m = 1; $m <= 12; $m++) {
                $yearlyTotal += $actuals[$category->id][$m] ?? 0;
                $key = $category->id . '-' . $m;
                $yearlyBudget += $budgets->get($key)->amount ?? 0;
            }
            $category->yearly_total = $yearlyTotal;
            $category->yearly_budget = $yearlyBudget;
            $category->budget_percentage = $yearlyBudget > 0
                ? round(($yearlyTotal / $yearlyBudget) * 100, 1)
                : 0;
            return $category;
        })
            ->filter(fn($c) => $c->yearly_total > 0)
            ->sortByDesc('yearly_total');

        // Calculate yearly totals for expense categories
        $wantsSet = $this->wantsCategoryNameSet();

        $expenseCategories = $expenseCategories->map(function ($category) use ($actuals, $budgets, $wantsSet) {
            $yearlyTotal = 0;
            $yearlyBudget = 0;
            for ($m = 1; $m <= 12; $m++) {
                $yearlyTotal += $actuals[$category->id][$m] ?? 0;
                $key = $category->id . '-' . $m;
                $yearlyBudget += $budgets->get($key)->amount ?? 0;
            }
            $category->yearly_total = $yearlyTotal;
            $category->yearly_budget = $yearlyBudget;
            $category->budget_percentage = $yearlyBudget > 0
                ? round(($yearlyTotal / $yearlyBudget) * 100, 1)
                : 0;
            // Tags this category for the 50/30/20 color-coding in the table —
            // see wantsCategoryNameSet() / WANTS_CATEGORY_NAMES above.
            $category->rule_group = $wantsSet->has(strtolower($category->name)) ? 'wants' : 'needs';
            return $category;
        })
            ->filter(fn($c) => $c->yearly_total > 0)
            ->sortByDesc('yearly_total');

        // Each category's share of its own type's yearly total — income
        // categories are compared against total yearly income, expense
        // categories against total yearly expenses, so the two sides never
        // get mixed into one misleading denominator.
        $incomeYearlyTotal = $incomeCategories->sum('yearly_total');
        $incomeCategories = $incomeCategories->map(function ($category) use ($incomeYearlyTotal) {
            $category->yearly_percentage = $incomeYearlyTotal > 0
                ? round(($category->yearly_total / $incomeYearlyTotal) * 100, 1)
                : 0;
            return $category;
        });

        $expenseYearlyTotal = $expenseCategories->sum('yearly_total');
        $expenseCategories = $expenseCategories->map(function ($category) use ($expenseYearlyTotal) {
            $category->yearly_percentage = $expenseYearlyTotal > 0
                ? round(($category->yearly_total / $expenseYearlyTotal) * 100, 1)
                : 0;
            return $category;
        });

        // Categories under 0.05% of their type's yearly total are noise as
        // individual line items — this filter only trims which rows are
        // *displayed*; $incomeCategories/$expenseCategories (used for the
        // TOTAL INCOME/EXPENSES rows) keep every category so totals stay
        // exact.
        $incomeCategoriesDisplay = $incomeCategories
            ->filter(fn($c) => $incomeYearlyTotal <= 0 || ($c->yearly_total / $incomeYearlyTotal) * 100 >= 0.05);

        $expenseCategoriesDisplay = $expenseCategories
            ->filter(fn($c) => $expenseYearlyTotal <= 0 || ($c->yearly_total / $expenseYearlyTotal) * 100 >= 0.05);

        // Get loan statistics for the year
        $loanStats = $this->getLoanStats($year);

        // Get savings withdrawals by month, netted against any amount that
        // was actually a savings→savings hop through an intermediate account
        // (e.g. Sanlam → M-Pesa → Etica), not real spending, and against
        // any withdrawal reversed back into savings within the window.
        $savingsWithdrawals = $this->calculateNetSavingsWithdrawals($year);

        // 50/30/20 rule breakdown per month — see calculate503020Breakdown()
        // for how each bucket is derived.
        $budgetRule = $this->calculate503020Breakdown($year);
        $ruleMonths = $this->ruleHistory((int) $minYear, (int) $year, $budgetRule);

        // Get accounts for the FAB component
        $accounts = Account::where('user_id', Auth::id())
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
        $referrerOwedByMonth = app(\App\Services\ReportDataService::class)
            ->getReferrerShareOwedByMonth(Auth::user(), (int) $year);

        // Net figures shown under the two interest rows.
        $netInterest = $this->netInterestByMonth((int) $year);

        return view('budgets.index', compact(
            'incomeCategories',
            'expenseCategories',
            'incomeCategoriesDisplay',
            'expenseCategoriesDisplay',
            'budgets',
            'actuals',
            'year',
            'currentMonth',
            'loanStats',
            'savingsWithdrawals',
            'minYear',
            'maxYear',
            'accounts',
            'budgetRule',
            'referrerOwedByMonth',
            'netInterest',
            'ruleMonths'
        ));
    }

    /**
     * Save (create or update) a single budget cell value.
     * Called via AJAX from the inline budget input.
     *
     * POST /budgets/save-cell
     * Body: { category_id, year, month, amount }
     */
    public function saveCell(Request $request)
    {
        $validated = $request->validate([
            'category_id' => 'required|integer|exists:categories,id',
            'year' => 'required|integer|min:2000|max:2100',
            'month' => 'required|integer|min:1|max:12',
            'amount' => 'required|numeric|min:0',
        ]);

        // Ensure the category belongs to the authenticated user
        $category = Category::where('id', $validated['category_id'])
            ->where('user_id', Auth::id())
            ->firstOrFail();

        $budget = Budget::updateOrCreate(
            [
                'user_id' => Auth::id(),
                'category_id' => $validated['category_id'],
                'year' => $validated['year'],
                'month' => $validated['month'],
            ],
            [
                'amount' => $validated['amount'],
            ]
        );

        return response()->json([
            'success' => true,
            'budget' => $budget,
        ]);
    }

    /**
     * Interest net of costs for each month of the year, keyed by income
     * category name then month (1-12). Uses the same calculation as the
     * Reports page: savings interest less savings expenses, and loan interest
     * less loan transaction costs and referrer share.
     */
    private function netInterestByMonth(int $year): array
    {
        $months = app(\App\Services\ReportDataService::class)->getMonthlyInterestIncome(
            Auth::user(), Carbon::create($year, 1, 1), Carbon::create($year, 12, 31)
        );

        $net = ['Interest' => [], 'Loan Interest' => []];

        foreach (array_values($months) as $index => $row) {
            $net['Interest'][$index + 1] = $row['savings_net'];
            $net['Loan Interest'][$index + 1] = $row['loan_net'];
        }

        return $net;
    }

    /**
     * Get loan statistics for display in budget.
     */
    private function getLoanStats($year)
    {
        $loansDisbursed = Loan::where('user_id', Auth::id())
            ->whereYear('disbursed_date', $year)
            ->sum('principal_amount');

        $loanPayments = DB::table('loan_payments')
            ->join('loans', 'loan_payments.loan_id', '=', 'loans.id')
            ->where('loans.user_id', Auth::id())
            ->whereYear('loan_payments.payment_date', $year)
            ->sum('loan_payments.amount');

        $activeLoanBalance = Loan::where('user_id', Auth::id())
            ->where('status', 'active')
            ->sum('balance');

        return [
            'disbursed' => $loansDisbursed,
            'payments' => $loanPayments,
            'active_balance' => $activeLoanBalance,
        ];
    }

    /**
     * Calculate monthly "Savings Used" figures, netting out any transfer
     * that was really a savings→savings move routed through an intermediate
     * wallet — since Savings accounts can't transfer to each other directly
     * (see TransferService::enforceTransferRules()), moving money between
     * two savings accounts always looks like: Savings A → Wallet → Savings B.
     *
     * Also nets out any withdrawal that was simply reversed — moved back
     * into savings through the same intermediate account — within an
     * 8-day window, even if that reversal isn't an immediate same-day hop.
     * Without this, a withdrawal that gets undone a few days later would
     * still be counted as spending, overstating "Savings Used".
     *
     * Withdrawals flagged as a client fund OR as lending are excluded
     * entirely up front — they're not the account owner's personal spend,
     * so they never enter the reversal-matching process below at all.
     *
     * Approach:
     *   1. Collect every "savings → non-savings" transfer (a candidate
     *      withdrawal) and every "non-savings → savings" transfer (a
     *      candidate re-deposit) for the year.
     *   2. For each withdrawal, look for re-deposits through the SAME
     *      intermediate account within SAVINGS_REVERSAL_WINDOW_DAYS and
     *      consume their amounts against the withdrawal (oldest-deposit-
     *      first, partial matches allowed).
     *   3. Only the unmatched remainder of each withdrawal counts as real
     *      "Savings Used" for that month.
     *
     * This covers both:
     *   - Same-day hops (Savings A → Wallet → Savings B), and
     *   - Slower reversals (withdraw, then change your mind and put it
     *     back within the week), without needing separate logic for each.
     */
    private function calculateNetSavingsWithdrawals(int $year): Collection
    {
        $withdrawals = DB::table('transfers')
            ->join('accounts as from_acc', 'transfers.from_account_id', '=', 'from_acc.id')
            ->join('accounts as to_acc', 'transfers.to_account_id', '=', 'to_acc.id')
            ->where('transfers.user_id', Auth::id())
            ->whereYear('transfers.date', $year)
            ->where('from_acc.type', 'savings')
            ->where('to_acc.type', '!=', 'savings')
            ->where('transfers.is_client_fund', false)
            ->where('transfers.is_lending', false)
            ->select(
                'transfers.id',
                'transfers.to_account_id as intermediate_account_id',
                'transfers.amount',
                'transfers.date'
            )
            ->orderBy('transfers.date')
            ->get();

        if ($withdrawals->isEmpty()) {
            return collect();
        }

        $deposits = DB::table('transfers')
            ->join('accounts as from_acc', 'transfers.from_account_id', '=', 'from_acc.id')
            ->join('accounts as to_acc', 'transfers.to_account_id', '=', 'to_acc.id')
            ->where('transfers.user_id', Auth::id())
            ->whereYear('transfers.date', $year)
            ->where('from_acc.type', '!=', 'savings')
            ->where('to_acc.type', 'savings')
            ->where('transfers.is_client_fund', false)
            ->select(
                'transfers.id',
                'transfers.from_account_id as intermediate_account_id',
                'transfers.amount',
                'transfers.date'
            )
            ->orderBy('transfers.date')
            ->get()
            ->map(fn($d) => (object)[
                'id' => $d->id,
                'intermediate_account_id' => $d->intermediate_account_id,
                'date' => Carbon::parse($d->date),
                'remaining' => (float)$d->amount,
            ])
            ->keyBy('id');

        $netByMonth = [];

        foreach ($withdrawals as $w) {
            $withdrawalDate = Carbon::parse($w->date);
            $reversalWindowEnd = $withdrawalDate->copy()->addDays(self::SAVINGS_REVERSAL_WINDOW_DAYS);
            $remainingToMatch = (float)$w->amount;

            $candidates = $deposits
                ->filter(fn($d) => $d->intermediate_account_id === $w->intermediate_account_id
                    && $d->remaining > 0
                    && $d->date->greaterThanOrEqualTo($withdrawalDate)
                    && $d->date->lessThanOrEqualTo($reversalWindowEnd)
                )
                ->sortBy('date');

            foreach ($candidates as $d) {
                if ($remainingToMatch <= 0) {
                    break;
                }

                $matched = min($remainingToMatch, $d->remaining);
                $remainingToMatch -= $matched;
                $deposits[$d->id]->remaining -= $matched;
            }

            $month = $withdrawalDate->month;
            $netByMonth[$month] = ($netByMonth[$month] ?? 0) + $remainingToMatch;
        }

        return collect($netByMonth)
            ->map(fn($total, $month) => (object)[
                'month' => $month,
                'total' => $total,
            ])
            ->keyBy('month');
    }

    /**
     * Lowercased set of WANTS_CATEGORY_NAMES for fast lookup. Shared by
     * calculate503020Breakdown() and index()'s category-group tagging, so
     * the table's color-coding and the 50/30/20 card's totals are always
     * based on the exact same classification.
     */
    private function wantsCategoryNameSet(): Collection
    {
        return collect(self::WANTS_CATEGORY_NAMES)
            ->map(fn($n) => strtolower($n))
            ->flip();
    }

    /**
     * 50/30/20 breakdown per month for the given year: Needs (expense
     * categories not in WANTS_CATEGORY_NAMES), Wants (expense categories in
     * WANTS_CATEGORY_NAMES), and Savings.
     *
     * Savings is NOT a category sum, and it is NOT "any net deposit into
     * Etica this month" either — see calculateSalaryTriggeredSavingsByMonth()
     * below. Only transfers into Etica that land within
     * SALARY_TO_SAVINGS_WINDOW_HOURS of a salary transaction count, since
     * the point of the 20% target is to measure salary discipline
     * specifically, not general movement of money into savings for
     * unrelated reasons (e.g. topping up Etica from a business payout).
     *
     * Uses the same exclusion constants and payment_method/Client Commission
     * handling as index()'s $actualsQuery, so figures here always agree with
     * the main budget table's TOTAL INCOME / TOTAL EXPENSES rows.
     *
     * Returns a collection keyed by month (1-12), each value an object with
     * income, needs, wants, savings (amounts) and needs_pct/wants_pct/
     * savings_pct (share of that month's income) plus needs_target/
     * wants_target/savings_target (50/30/20 of that month's income).
     */
    private function calculate503020Breakdown(int $year): Collection
    {
        $wantsSet   = $this->wantsCategoryNameSet();
        $lendingSet = collect(self::LENDING_COST_CATEGORY_NAMES)
            ->map(fn($n) => strtolower($n))
            ->flip();

        $expenseCategoryGroup = Category::where('user_id', Auth::id())
            ->where('type', 'expense')
            ->whereNotIn('name', array_merge(self::EXCLUDED_LOAN_CATEGORIES, self::EXCLUDED_ROLLING_FUND_CATEGORIES))
            ->get()
            ->mapWithKeys(function ($c) use ($wantsSet, $lendingSet) {
                $name = strtolower($c->name);

                return [$c->id => match (true) {
                    $lendingSet->has($name) => 'lending',
                    $wantsSet->has($name)   => 'wants',
                    default                 => 'needs',
                }];
            });

        $expenseActuals = Transaction::query()
            ->selectRaw('category_id, MONTH(COALESCE(period_date, date)) as month, SUM(amount) as total')
            ->where('user_id', Auth::id())
            ->whereYear(DB::raw('COALESCE(period_date, date)'), $year)
            ->where(function ($q) {
                $q->where('payment_method', '!=', 'Client Fund')
                    ->where('payment_method', '!=', 'Client Commission')
                    ->orWhereNull('payment_method');
            })
            ->whereHas('category', function ($q) {
                $q->where('type', 'expense')
                    ->whereNotIn('name', array_merge(
                        self::EXCLUDED_LOAN_CATEGORIES,
                        self::EXCLUDED_ROLLING_FUND_CATEGORIES,
                        ['Client Funds']
                    ));
            })
            ->groupBy('category_id', DB::raw('MONTH(COALESCE(period_date, date))'))
            ->get();

        $needsByMonth = array_fill(1, 12, 0.0);
        $wantsByMonth = array_fill(1, 12, 0.0);

        foreach ($expenseActuals as $row) {
            $group = $expenseCategoryGroup[$row->category_id] ?? 'needs';

            if ($group === 'lending') {
                continue; // lending costs don't belong in Needs or Wants
            }

            if ($group === 'wants') {
                $wantsByMonth[$row->month] += (float)$row->total;
            } else {
                $needsByMonth[$row->month] += (float)$row->total;
            }
        }

        $incomeByMonth = Transaction::query()
            ->selectRaw('MONTH(COALESCE(period_date, date)) as month, SUM(amount) as total')
            ->where('user_id', Auth::id())
            ->whereYear(DB::raw('COALESCE(period_date, date)'), $year)
            ->where(function ($q) {
                $q->where(function ($q2) {
                    $q2->where('payment_method', '!=', 'Client Fund')
                        ->where('payment_method', '!=', 'Client Commission')
                        ->orWhereNull('payment_method');
                })
                    ->orWhereExists(function ($query) {
                        $query->select(DB::raw(1))
                            ->from('categories')
                            ->whereColumn('categories.id', 'transactions.category_id')
                            ->where('categories.type', 'income')
                            ->where('transactions.payment_method', 'Client Commission');
                    });
            })
            ->whereHas('category', function ($q) {
                $q->where('type', 'income')
                    ->whereNotIn('name', array_merge(self::EXCLUDED_LOAN_CATEGORIES, self::EXCLUDED_ROLLING_FUND_CATEGORIES));
            })
            ->groupBy(DB::raw('MONTH(COALESCE(period_date, date))'))
            ->pluck('total', 'month');

        $savingsByMonth = $this->calculateSalaryTriggeredSavingsByMonth($year);

        $breakdown = collect();

        for ($m = 1; $m <= 12; $m++) {
            $income  = (float)($incomeByMonth[$m] ?? 0);
            $needs   = $needsByMonth[$m];
            $wants   = $wantsByMonth[$m];
            $savings = $savingsByMonth[$m] ?? 0.0;

            $breakdown->put($m, (object)[
                'income'         => $income,
                'needs'          => $needs,
                'wants'          => $wants,
                'savings'        => $savings,
                'needs_pct'      => $income > 0 ? round(($needs / $income) * 100, 1) : 0,
                'wants_pct'      => $income > 0 ? round(($wants / $income) * 100, 1) : 0,
                'savings_pct'    => $income > 0 ? round(($savings / $income) * 100, 1) : 0,
                'needs_target'   => round($income * 0.50, 0),
                'wants_target'   => round($income * 0.30, 0),
                'savings_target' => round($income * 0.20, 0),
            ]);
        }

        return $breakdown;
    }

    /**
     * For every salary transaction (category name LIKE '%salary%') in the
     * year, sums transfers into the dedicated Etica savings account that
     * land within SALARY_TO_SAVINGS_WINDOW_HOURS hours of that salary's
     * date. A transfer is matched to the EARLIEST salary transaction whose
     * window it falls into and is never counted twice, so two salary
     * payments close together can't both claim credit for the same
     * transfer.
     *
     * Amounts are attributed to the month the TRANSFER happened in (not the
     * month the salary landed), since that's when the saving actually
     * occurred — matters near a month boundary, e.g. salary on Jan 31,
     * transfer on Feb 1.
     *
     * Deliberately scoped to Etica by name (not every account of type
     * 'savings') — see the note on isEticaAccount()-style scoping elsewhere
     * in this app (ReportDataService). A second savings-type account (e.g.
     * Sanlam MMF) must never count here.
     *
     * Returns [month => total], months with nothing matched omitted.
     */
    private function calculateSalaryTriggeredSavingsByMonth(int $year): array
    {
        $salaryTransactions = Transaction::where('user_id', Auth::id())
            ->whereBetween('date', [
                Carbon::create($year, 1, 1)->subHours(self::SALARY_TO_SAVINGS_WINDOW_HOURS)->toDateTimeString(),
                Carbon::create($year, 12, 31)->endOfDay()->toDateTimeString(),
            ])
            ->whereHas('category', fn($q) => $q->where('name', 'like', '%salary%'))
            ->orderBy('date')
            ->get(['id', 'date', 'amount']);

        if ($salaryTransactions->isEmpty()) {
            return [];
        }

        $matchedTransferIds = [];
        $byMonth = [];

        foreach ($salaryTransactions as $salary) {
            $salaryDate = Carbon::parse($salary->date);
            $windowEnd = $salaryDate->copy()->addHours(self::SALARY_TO_SAVINGS_WINDOW_HOURS);

            $transfers = DB::table('transfers')
                ->join('accounts as to_acc', 'transfers.to_account_id', '=', 'to_acc.id')
                ->where('transfers.user_id', Auth::id())
                ->where('to_acc.type', 'savings')
                ->whereRaw("LOWER(to_acc.name) LIKE '%etica%'")
                ->where('transfers.is_client_fund', false)
                ->whereBetween('transfers.date', [
                    $salaryDate->toDateTimeString(),
                    $windowEnd->toDateTimeString(),
                ])
                ->select('transfers.id', 'transfers.amount', 'transfers.date')
                ->orderBy('transfers.date')
                ->get();

            foreach ($transfers as $t) {
                if (in_array($t->id, $matchedTransferIds, true)) {
                    continue; // already credited to an earlier salary's window
                }
                $matchedTransferIds[] = $t->id;
                $transferDate = Carbon::parse($t->date);
                if ($transferDate->year !== $year) {
                    continue;
                }
                $month = $transferDate->month;
                $byMonth[$month] = ($byMonth[$month] ?? 0) + (float)$t->amount;
            }
        }

        return $byMonth;
    }
    /**
     * 50/30/20 amounts for every month from the first to the last with activity,
     * keyed "YYYY-MM", so the card can total any period in the browser.
     */
    private function ruleHistory(int $firstYear, int $pageYear, Collection $pageYearBreakdown): array
    {
        $currentYear = (int) date('Y');
        $months = [];

        for ($y = min($firstYear, $pageYear); $y <= max($currentYear, $pageYear); $y++) {
            $breakdown = $y === $pageYear ? $pageYearBreakdown : $this->calculate503020Breakdown($y);

            foreach ($breakdown as $m => $row) {
                $months[sprintf('%d-%02d', $y, $m)] = [
                    'income'  => $row->income,
                    'needs'   => $row->needs,
                    'wants'   => $row->wants,
                    'savings' => $row->savings,
                ];
            }
        }

        // Trim empty months off both ends, but keep the month the card opens on.
        $default = sprintf('%d-%02d', $pageYear, $pageYear === $currentYear ? (int) date('n') : 12);
        $active = array_keys(array_filter($months, fn ($row) => array_sum($row) > 0));
        $from = min([...$active, $default]);
        $to = max([...$active, $default]);

        return array_filter($months, fn ($key) => $key >= $from && $key <= $to, ARRAY_FILTER_USE_KEY);
    }
}
