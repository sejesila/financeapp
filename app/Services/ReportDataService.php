<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Budget;
use App\Models\ClientFund;
use App\Models\ClientFundTransaction;
use App\Models\Loan;
use App\Models\LoanGiven;
use App\Models\LoanGivenPayment;
use App\Models\LoanPayment;
use App\Models\RetirementEntry;
use App\Models\RetirementFund;
use App\Models\Sacco;
use App\Models\SaccoEntry;
use App\Models\SaccoLoan;
use App\Models\SaccoLoanPayment;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class ReportDataService
{
    private const MIN_SALARY_AMOUNT_FOR_SAVINGS_RATE = 40000;
    private const SALARY_TO_SAVINGS_WINDOW_HOURS = 72;
    private const SAVINGS_REVERSAL_WINDOW_DAYS = 8;
    /**
     * Category names that represent loan mechanics, balance corrections, or
     * client-fund passthrough — never the user's own real income or spending.
     * This is the single canonical list; DashboardController, BudgetController,
     * and ReportsController all pull from here via the accessor below instead
     * of maintaining their own copies. Previously each controller hardcoded
     * its own version of this list and they drifted apart — e.g. Dashboard
     * omitted 'Friend Loan Given' from its expense exclusions (so lending
     * money to someone spiked "This Month" spending there but nowhere else)
     * and omitted 'Loan Interest' from income (so closed loan-given interest
     * got folded into regular income there but nowhere else). Any category
     * added here automatically stops leaking into all four surfaces at once.
     */
    public const NON_SPENDING_CATEGORY_NAMES = [
        'Loan Disbursement',
        'Loan Receipt',
        'Balance Adjustment',
        'Client Funds',
        'Friend Loan Given',   // disbursement — not a real expense
        'Loan Recovery',       // principal returning — not real income
        'Rolling Funds',
    ];

    /**
     * Accessor so callers don't reference the const directly (keeps the
     * option open to make this dynamic/DB-driven later without breaking
     * every call site).
     */
    public static function nonSpendingCategoryNames(): array
    {
        return self::NON_SPENDING_CATEGORY_NAMES;
    }

    /**
     * Generate annual report for the prior full year
     */
    public function generateAnnualReport(User $user): array
    {
        $year = now()->subYear()->year;
        $startDate = Carbon::create($year, 1, 1)->startOfDay();
        $endDate = Carbon::create($year, 12, 31)->endOfDay();

        Log::info('Generating annual report for user: ' . $user->email . ' | year: ' . $year);

        $report = $this->generateReport($user, $startDate, $endDate, 'annual');

        // Load ALL budget records for the year in one query
        $allBudgets = Budget::where('user_id', $user->id)
            ->where('year', $year)
            ->get()
            ->groupBy('month')
            ->map(fn($group) => $group->keyBy('category_id'));

        // Load all lookback transactions once (3 months before Jan 1) — fixes N+1
        $lookbackStart = Carbon::create($year, 1, 1)->startOfDay()->subMonths(3)->startOfMonth();
        $lookbackEnd = Carbon::create($year, 1, 1)->startOfDay()->subDay()->endOfDay();
        $lookbackTx = $this->getFilteredTransactions($user, $lookbackStart, $lookbackEnd);

        $monthlyBreakdown = [];
        for ($month = 1; $month <= 12; $month++) {
            $mStart = Carbon::create($year, $month, 1)->startOfDay();
            $mEnd = $mStart->copy()->endOfMonth()->endOfDay();

            $monthTransactions = $this->getFilteredTransactions($user, $mStart, $mEnd);

            $mIncome = $monthTransactions->filter(fn($t) => $t->category->type === 'income')->sum('amount');
            $mExpenses = $monthTransactions->filter(fn($t) => $t->category->type === 'expense')->sum('amount');
            $mNet = $mIncome - $mExpenses;

            // Stored budgets for this month, keyed by category_id
            $monthBudgets = $allBudgets->get($month, collect());

            // Actual spend per category
            $actualByCat = $monthTransactions
                ->filter(fn($t) => $t->category->type === 'expense')
                ->groupBy('category_id')
                ->map(fn($group) => [
                    'name' => $group->first()->category->name,
                    'spent' => $group->sum('amount'),
                ]);

            // Use pre-loaded lookback transactions instead of re-querying
            $baselines = $this->buildRollingBaselines($user, $mStart, lookbackMonths: 3, preloadedTx: $lookbackTx);

            $allCatIds = $actualByCat->keys()
                ->merge($monthBudgets->keys())
                ->unique();

            $categoryPerformance = [];
            $totalBudgeted = 0;
            $totalSpent = 0;
            $catsOver = 0;
            $catsUnder = 0;

            foreach ($allCatIds as $catId) {
                $spent = $actualByCat[$catId]['spent'] ?? 0;
                if ($spent === 0) continue;

                $catName = $actualByCat[$catId]['name']
                    ?? $baselines[$catId]['name']
                    ?? 'Unknown';
                $hasBudget = $monthBudgets->has($catId);
                $budgeted = $hasBudget
                    ? (float)$monthBudgets[$catId]->amount
                    : ($baselines[$catId]['baseline'] ?? $spent);

                $remaining = $budgeted - $spent;
                $percentage = $budgeted > 0 ? ($spent / $budgeted) * 100 : 100;

                $categoryPerformance[] = [
                    'category' => $catName,
                    'budgeted' => round($budgeted, 2),
                    'spent' => round($spent, 2),
                    'remaining' => round($remaining, 2),
                    'percentage' => round($percentage, 1),
                    'has_budget' => $hasBudget,
                    'months_used' => $baselines[$catId]['months_used'] ?? 0,
                    'is_new' => ($baselines[$catId]['months_used'] ?? 0) === 0,
                ];

                $totalBudgeted += $budgeted;
                $totalSpent += $spent;
                $percentage >= 100 ? $catsOver++ : $catsUnder++;
            }

            usort($categoryPerformance, fn($a, $b) => $b['percentage'] <=> $a['percentage']);

            // Income budgets for the month
            $mIncomeBudgeted = $monthBudgets
                ->filter(fn($b) => optional($b->category)->type === 'income')
                ->sum('amount');

            $monthlyBreakdown[] = [
                'month' => $mStart->format('F Y'),
                'month_short' => $mStart->format('M'),
                'income' => $mIncome,
                'expenses' => $mExpenses,
                'net_flow' => $mNet,
                'savings_rate' => $mIncome > 0 ? ($mNet / $mIncome) * 100 : 0,
                'transaction_count' => $monthTransactions->count(),
                'budgeted_expenses' => round($totalBudgeted, 2),
                'budgeted_income' => round($mIncomeBudgeted, 2),
                'budget_variance' => round($totalBudgeted - $totalSpent, 2),
                'cats_over_budget' => $catsOver,
                'cats_under_budget' => $catsUnder,
                'category_performance' => $categoryPerformance,
            ];
        }

        $collection = collect($monthlyBreakdown);
        $bestMonth = $collection->sortByDesc('net_flow')->first();
        $worstMonth = $collection->sortBy('net_flow')->first();
        $profitMonths = $collection->where('net_flow', '>', 0)->count();

        // Annual budget summary across all months
        $annualBudgetedExpenses = $collection->sum('budgeted_expenses');
        $annualActualExpenses = $collection->sum('expenses');
        $annualBudgetVariance = $annualBudgetedExpenses - $annualActualExpenses;
        $monthsOverBudget = $collection->where('cats_over_budget', '>', 0)->count();

        $loansPaidInYear = $this->getLoanPaymentsInPeriod($user, $startDate, $endDate);
        $loansRepaidDuringYear = $this->getLoansRepaidInPeriod($user, $startDate, $endDate);

        $priorYearStart = Carbon::create($year - 1, 1, 1)->startOfDay();
        $priorYearEnd = Carbon::create($year - 1, 12, 31)->endOfDay();
        $priorYearIncome = $this->getFilteredTransactions($user, $priorYearStart, $priorYearEnd)
            ->filter(fn($t) => $t->category->type === 'income')
            ->sum('amount');

        $report['monthly_breakdown'] = $monthlyBreakdown;
        $report['best_month'] = $bestMonth;
        $report['worst_month'] = $worstMonth;
        $report['profitable_months'] = $profitMonths;
        $report['loans_paid_in_period'] = $loansPaidInYear;
        $report['loans_repaid_in_period'] = $loansRepaidDuringYear;
        $report['prior_period_income'] = $priorYearIncome;
        $report['income_trend'] = $priorYearIncome > 0
            ? (($report['income'] - $priorYearIncome) / $priorYearIncome) * 100
            : null;
        $report['period_type'] = 'annual';
        $report['year'] = $year;
        $report['salary_savings_rate'] = $this->getSalarySavingsRate($user, $startDate, $endDate);
        $report['annual_budgeted_expenses'] = $annualBudgetedExpenses;
        $report['annual_budget_variance'] = $annualBudgetVariance;
        $report['months_over_budget'] = $monthsOverBudget;

        return $report;
    }

    /**
     * Generate monthly report for the prior month
     */
    public function generateMonthlyReport(User $user): array
    {
        $lastMonth = now()->subMonthNoOverflow();
        $startDate = $lastMonth->copy()->startOfMonth();
        $endDate = $lastMonth->copy()->endOfMonth();

        $report = $this->generateReport($user, $startDate, $endDate, 'monthly');

        $report['loans_paid_in_period'] = $this->getLoanPaymentsInPeriod($user, $startDate, $endDate);
        $report['loans_repaid_in_period'] = $this->getLoansRepaidInPeriod($user, $startDate, $endDate);

        $prevStart = $startDate->copy()->subMonth()->startOfMonth();
        $prevEnd = $prevStart->copy()->endOfMonth();

        $priorMonthIncome = $this->getFilteredTransactions($user, $prevStart, $prevEnd)
            ->filter(fn($t) => $t->category->type === 'income')
            ->sum('amount');

        $report['prior_period_income'] = $priorMonthIncome;
        $report['income_trend'] = $priorMonthIncome > 0
            ? (($report['income'] - $priorMonthIncome) / $priorMonthIncome) * 100
            : null;

        $budgetPerf = collect($report['budget_performance']);
        $report['budgets_under'] = $budgetPerf->where('percentage', '<=', 100)->count();
        $report['budgets_over'] = $budgetPerf->where('percentage', '>', 100)->count();
        $report['budgets_total'] = $budgetPerf->count();

        $report['salary_savings_rate'] = $this->getSalarySavingsRate($user, $startDate, $endDate);

        return $report;
    }

    /**
     * Generate custom period report
     */
    public function generateCustomReport(User $user, Carbon $startDate, Carbon $endDate): array
    {
        return $this->generateReport($user, $startDate, $endDate, 'custom');
    }

    /**
     * Get filtered transactions — excludes client fund pass-throughs and loan-related entries.
     * Matches the filtering logic used in BudgetController.
     */
    private function getFilteredTransactions(User $user, Carbon $startDate, Carbon $endDate)
    {
        return Transaction::query()
            ->where('user_id', $user->id)
            ->whereBetween('date', [$startDate->copy()->startOfDay(), $endDate->copy()->endOfDay()])
            ->where(function ($q) {
                $q->whereNull('payment_method')
                    ->orWhere(function ($q2) {
                        $q2->where('payment_method', '!=', 'Client Fund')
                            ->where('payment_method', '!=', 'Client Commission');
                    })
                    ->orWhere(function ($q2) {
                        $q2->where('payment_method', 'Client Commission')
                            ->whereHas('category', fn($c) => $c->where('type', 'income'));
                    });
            })
            ->whereHas('category', function ($q) {
                $q->whereIn('type', ['income', 'expense'])
                    ->whereNotIn('name', self::NON_SPENDING_CATEGORY_NAMES);
            })
            ->with(['category', 'account'])
            ->get();
    }

    /**
     * Build a rolling-average budget baseline for the given month.
     *
     * For each expense category that has any spend in the report period we look
     * at the three full calendar months immediately before $startDate and take
     * the average monthly spend as the "budget" target.  If a category has
     * fewer than three prior months of data we still use whatever months exist
     * (minimum 1), so a new category is never silently excluded.
     *
     * Returns an array keyed by category_id:
     *   [ category_id => ['name' => string, 'baseline' => float, 'months_used' => int] ]
     */
    private function buildRollingBaselines(User $user, Carbon $startDate, int $lookbackMonths = 3, ?Collection $preloadedTx = null): array
    {
        $baselines = [];

        for ($i = 1; $i <= $lookbackMonths; $i++) {
            $mStart = $startDate->copy()->subMonths($i)->startOfMonth();
            $mEnd = $mStart->copy()->endOfMonth();

            if ($preloadedTx !== null) {
                $monthTx = $preloadedTx->filter(function ($t) use ($mStart, $mEnd) {
                    $date = Carbon::parse($t->date);
                    return $date->between($mStart, $mEnd) && $t->category->type === 'expense';
                });
            } else {
                $monthTx = $this->getFilteredTransactions($user, $mStart, $mEnd)
                    ->filter(fn($t) => $t->category->type === 'expense');
            }

            foreach ($monthTx->groupBy('category_id') as $catId => $group) {
                if (!isset($baselines[$catId])) {
                    $baselines[$catId] = [
                        'name' => $group->first()->category->name,
                        'total' => 0.0,
                        'months_used' => 0,
                    ];
                }
                $baselines[$catId]['total'] += $group->sum('amount');
                $baselines[$catId]['months_used'] += 1;
            }
        }

        foreach ($baselines as $catId => &$data) {
            $data['baseline'] = $data['months_used'] > 0
                ? $data['total'] / $data['months_used']
                : 0.0;
            unset($data['total']);
        }
        unset($data);

        return $baselines;
    }

    /**
     * Core report generation logic
     */
    private function generateReport(User $user, Carbon $startDate, Carbon $endDate, string $type): array
    {
        $startDate = $startDate->copy()->startOfDay();
        $endDate   = $endDate->copy()->endOfDay();
        $accounts = Account::where('user_id', $user->id)->where('is_active', true)->get();

        // Historical client funds balance — the TRUE total still owed to
        // every client as of $endDate, across every account, reconstructed
        // directly from amount_received (see getClientFundsBalanceAsAt()
        // below). Computed once, up front, because it now feeds THREE things
        // that must all agree with each other:
        //   1. The per-account savings (Etica) shortfall check just below.
        //   2. $ownedSavings / net worth further down.
        //   3. The "excludes X" informational footnote.
        // Previously (1) and (2) each called a scoped, per-account variant
        // that only counted client funds specifically traceable into that
        // one account — which understated the real liability whenever money
        // moved between accounts without a tagged Transfer. Etica is now
        // checked against the full amount owed to every client, not just the
        // portion historically traced into it.
        $totalClientFunds = $this->getClientFundsBalanceAsAt($user, $endDate);

        // Reconstruct each account's balance as of $endDate, not today.
        //
        // Client-fund netting (and the shortfall diagnostic below) is scoped
        // to the dedicated SAVINGS account (Etica) only. Etica is the account
        // client money is actually meant to be parked in; M-Pesa, I&M Bank,
        // Cash, Airtel Money, and M-Shwari are day-to-day working float. Even
        // if a ClientFund record happens to be tagged to one of those main/
        // wallet accounts, we deliberately do NOT net client funds against
        // them here and we never flag them as "short" — their balance is
        // shown exactly as reconstructed from the ledger, untouched. Only
        // Etica participates in the client_funds_as_at / shortfall logic.
        //
        // NOTE: Etica is netted against $totalClientFunds — the FULL global
        // obligation, not just the slice of it traced specifically into
        // Etica. If a user ever has more than one active savings account
        // this would double-count the liability across them (each would
        // independently subtract the same global total); the rest of this
        // file already assumes a single savings account ("Etica") is the
        // only one that exists, so this is safe for now but would need
        // revisiting if that assumption ever changes.
        $accountsAsAt = $accounts->map(function ($account) use ($endDate, $totalClientFunds) {
            $rawBalance = $this->getAccountBalanceAsAt($account, $endDate);

            if (! $this->isEticaAccount($account)) {   // was: $account->type !== 'savings'
                $account->raw_balance_as_at = $rawBalance;
                $account->client_funds_as_at = 0.0;
                $account->balance_as_at = $rawBalance;
                $account->client_fund_shortfall = 0.0;
                return $account;
            }

            $clientFundsInAccount = $totalClientFunds;

            // Positive only when this account's tagged client funds exceed what's
            // actually sitting in it — i.e. client money was borrowed against
            // without a tracked Transfer recording the movement (see
            // ClientFundController::recordBorrowed / reconcileBorrowed, which are
            // bookkeeping-only and don't create a Transfer). Previously this was
            // only Log::warning()'d and the account's display balance silently
            // clamped to 0 — invisible to the user, and if it clamped to exactly
            // 0 the account also vanished entirely from the report's Account
            // Overview table (see the blade templates' zero-balance filter).
            // Recording it on the account lets the report surface it instead.
            //
            // NOTE: this remains a per-account DISPLAY diagnostic only — it is
            // no longer used in the net-worth calculation below. $clientFundsInAccount
            // is now the FULL amount still owed to every client (see above), so
            // the entire liability is baked into client_funds_as_at and
            // therefore into $totalBalanceUnclamped below. No separate
            // adjustment for unreturned borrowing is needed in net worth;
            // getUnreturnedBorrowedAsAt() further down exists purely to
            // surface that figure as its own report line item.
            $shortfall = max(0, $clientFundsInAccount - $rawBalance);

            if ($shortfall > 0) {
                Log::warning('ReportDataService: client funds exceed reconstructed account balance', [
                    'account_id' => $account->id,
                    'account_name' => $account->name,
                    'as_at_date' => $endDate->toDateString(),
                    'raw_balance' => $rawBalance,
                    'client_funds' => $clientFundsInAccount,
                    'shortfall' => -$shortfall,
                ]);
            }

            $account->raw_balance_as_at = $rawBalance;
            $account->client_funds_as_at = $clientFundsInAccount;
            $account->balance_as_at = max(0, $rawBalance - $clientFundsInAccount);
            $account->client_fund_shortfall = $shortfall;
            return $account;
        });

// balance_as_at is clamped for the savings account only (an account can't
// show negative cash there), which can silently drop money from a naive sum
// when Etica's client funds exceed its own balance — exactly the Sanlam MMF
// scenario. total_balance must therefore never be a sum of the clamped
// display values; it's the pooled raw balance minus pooled client funds
// (client funds only ever being non-zero for the savings account now),
// computed once, unaffected by any single account's shortfall.
        $totalBalanceUnclamped = $accountsAsAt->sum('raw_balance_as_at') - $accountsAsAt->sum('client_funds_as_at');
        $totalBalance = max(0, $totalBalanceUnclamped);

        // Which accounts (if any) are carrying a shortfall, and how much in
        // total — surfaced to the report templates so the user can see WHERE
        // the gap comes from. Since client-fund netting is now scoped to the
        // savings account only, this will only ever contain Etica.
        $accountsWithShortfall = $accountsAsAt->where('client_fund_shortfall', '>', 0);
        $totalClientFundShortfall = $accountsWithShortfall->sum('client_fund_shortfall');

        $activeLoans = Loan::where('user_id', $user->id)->where('status', 'active')->with('account')->get();
        $totalLoanBalance = $activeLoans->sum('balance');
        $activeLoansGiven = LoanGiven::where('user_id', $user->id)->where('status', 'active')->get();
        $totalLoansGivenBalance = $activeLoansGiven->sum('outstanding_amount'); // was: sum('balance')

        // Historical savings balance — what was actually in savings at period end, not today
        $savingsBalance = $this->getSavingsBalanceAsAt($user, $endDate);

        // For working out how much of the SAVINGS balance is actually owned,
        // net it against $totalClientFunds — the FULL amount owed to every
        // client, not just the slice historically traced into savings
        // accounts specifically. Etica is the only account this report nets
        // client funds against (see above), so this is the same comparison
        // being made there: "does Etica's cash cover everything owed to
        // clients, full stop."
        //
        // NOTE: $ownedSavings is a DISPLAY figure for the "Savings Accounts"
        // line in the report banners AND feeds net worth directly below (see
        // $netWorth) — unlike $totalBalanceUnclamped, which pools ALL
        // accounts, $ownedSavings is Etica-only by design (main/wallet
        // accounts are intentionally excluded from net worth — see $netWorth
        // below), so there's no double-counting to worry about here.
        //
        // No max(0, ...) clamp: if what's owed to clients exceeds what's
        // actually sitting in Etica, that's a real deficit, and hiding it
        // behind a floor of 0 would silently understate how much you owe.
        $ownedSavings = $savingsBalance - $totalClientFunds;

        // Direct ledger figure for money borrowed from client funds for
        // personal use and not yet returned — mirrors
        // ClientFundController::index()'s $summary['total_borrowed'], but
        // as-at $endDate rather than live. Surfaced to the report purely as
        // its own "Borrowed (Unreturned)" line item — see the note on
        // $shortfall above and on $netWorth below for why this figure is NOT
        // subtracted again in net worth: that liability is already fully
        // reflected in $totalClientFunds / client_funds_as_at.
        $totalUnreturnedBorrowed = $this->getUnreturnedBorrowedAsAt($user, $endDate);
        $saccoSummary      = $this->getSaccoSummary($user, $startDate, $endDate);
        $retirementSummary = $this->getRetirementSummary($user, $startDate, $endDate);

// Net worth = only the money you actually own in savings (Etica — savings
// accounts, net of the FULL amount owed to every client, not just what's
// traced into Etica specifically) + money owed back to you (Outstanding
// Loans Given, gross) - money you owe on active loans.
//
// Main/wallet accounts (M-Pesa, I&M Bank, Cash, Airtel Money, M-Shwari) are
// deliberately EXCLUDED here — that cash is working capital / day-to-day
// float, not something you're tracking as "wealth" for this figure. Only
// Etica (type = 'savings') counts, and $ownedSavings now nets the ENTIRE
// client-fund liability against it (see above) rather than just the portion
// historically traced there — so if clients are collectively owed more than
// Etica actually holds, that full shortfall shows up here as a negative
// contribution, even though the missing money physically sits in (or was
// spent from) other accounts.
//
// No outer max(0, ...): you can legitimately owe more than you own, and
// clamping here would hide that.
        // Liquid net worth: Etica savings (net of client funds) + loans given - active loans
// + Sacco net position (shares + deposits + wallet - Sacco loans).
// Retirement funds are deliberately excluded: they're locked until retirement.
        $netWorth = $ownedSavings
            + $totalLoansGivenBalance
            - $totalLoanBalance
            + ($saccoSummary['net_position'] ?? 0);


        // --- Transactions ---
        $transactions = $this->getFilteredTransactions($user, $startDate, $endDate)
            ->sortBy(fn($t) => $t->date)
            ->reverse()
            ->values();

        $income = $transactions->filter(fn($t) => $t->category->type === 'income')->sum('amount');
        $expenses = $transactions->filter(fn($t) => $t->category->type === 'expense')->sum('amount');
        $netFlow = $income - $expenses;

        $topCategories = $transactions
            ->filter(fn($t) => $t->category->type === 'expense')
            ->groupBy('category_id')
            ->map(fn($group) => [
                'category' => $group->first()->category->name,
                'amount' => $group->sum('amount'),
                'count' => $group->count(),
            ])
            ->sortByDesc('amount')
            ->take(5)
            ->values();

        $largestTransactions = $transactions
            ->filter(fn($t) => $t->category->type === 'expense')
            ->sortByDesc('amount')
            ->take(5)
            ->values();

        $dailySpending = $transactions
            ->filter(fn($t) => $t->category->type === 'expense')
            ->groupBy(fn($t) => Carbon::parse($t->date)->format('Y-m-d'))
            ->map(fn($group, $date) => [
                'date' => Carbon::parse($date)->format('M d'),
                'amount' => $group->sum('amount'),
            ])
            ->sortKeys()
            ->values();

        // --- Budget Performance (monthly only) ---
        $budgetPerformance = [];

        if ($type === 'monthly') {
            $reportMonth = $startDate->month;
            $reportYear = $startDate->year;

            $storedBudgets = Budget::where('user_id', $user->id)
                ->where('year', $reportYear)
                ->where('month', $reportMonth)
                ->get()
                ->keyBy('category_id');

            $baselines = $this->buildRollingBaselines($user, $startDate, lookbackMonths: 3);

            $actualByCat = $transactions
                ->filter(fn($t) => $t->category->type === 'expense')
                ->groupBy('category_id')
                ->map(fn($group) => [
                    'name' => $group->first()->category->name,
                    'spent' => $group->sum('amount'),
                ]);

            $allCategoryIds = $actualByCat->keys()
                ->merge($storedBudgets->keys())
                ->unique();

            foreach ($allCategoryIds as $catId) {
                $spent = $actualByCat[$catId]['spent'] ?? 0;
                if ($spent === 0) continue;

                $catName = $actualByCat[$catId]['name']
                    ?? $storedBudgets[$catId]?->category?->name
                    ?? $baselines[$catId]['name']
                    ?? 'Unknown';

                $hasBudget = isset($storedBudgets[$catId]);
                $baseline = $hasBudget
                    ? (float)$storedBudgets[$catId]->amount
                    : ($baselines[$catId]['baseline'] ?? $spent);
                $monthsUsed = $baselines[$catId]['months_used'] ?? 0;
                $remaining = $baseline - $spent;
                $percentage = $baseline > 0 ? ($spent / $baseline) * 100 : ($spent > 0 ? 100 : 0);

                $budgetPerformance[] = [
                    'category' => $catName,
                    'budgeted' => round($baseline, 2),
                    'spent' => round($spent, 2),
                    'remaining' => round($remaining, 2),
                    'percentage' => round($percentage, 1),
                    'months_used' => $monthsUsed,
                    'is_new' => $monthsUsed === 0,
                    'has_budget' => $hasBudget,
                ];
            }

            usort($budgetPerformance, fn($a, $b) => $b['percentage'] <=> $a['percentage']);
        }

        $insights = $this->generateInsights($user, $transactions, $startDate, $endDate, $type);

        $investmentIncome = $this->getInvestmentIncome($user, $startDate, $endDate);
        $loansGivenActivity = $this->getLoansGivenActivityInPeriod($user, $startDate, $endDate);
        $loanGivenInterestIncome = $this->getLoanGivenInterestIncome($user, $startDate, $endDate);
        $loansGivenStats = $this->getLoansGivenStats($user, $startDate, $endDate);
        $totalInterestIncome = (float)$investmentIncome['total'] + $loanGivenInterestIncome;


        return [
            'period_type' => $type,
            'start_date' => $startDate->format('M d, Y'),
            'end_date' => $endDate->format('M d, Y'),
            'user' => $user,
            'accounts' => $accountsAsAt,
            'total_balance' => $totalBalance,
            'savings_balance' => $ownedSavings,
            'total_loans' => $totalLoanBalance,
            'total_loans_given' => $totalLoansGivenBalance,
            'total_client_funds' => $totalClientFunds,
            'account_client_fund_shortfalls' => $accountsWithShortfall->map(fn($a) => [
                'name' => $a->name,
                'shortfall' => (float)$a->client_fund_shortfall,
            ])->values(),
            'total_client_fund_shortfall' => (float)$totalClientFundShortfall,
            'total_unreturned_borrowed' => (float)$totalUnreturnedBorrowed,
            'net_worth' => $netWorth,
            'transactions' => match ($type) {
                'annual' => $transactions->take(50),
                'monthly' => $transactions->take(30),
                default => $transactions->take(25),
            },
            'transaction_count' => $transactions->count(),
            'income' => $income,
            'expenses' => $expenses,
            'net_flow' => $netFlow,
            'savings_rate' => $income > 0 ? ($netFlow / $income) * 100 : 0,
            'top_categories' => $topCategories,
            'largest_transactions' => $largestTransactions,
            'daily_spending' => $dailySpending,
            'active_loans' => $activeLoans,
            'active_loans_given' => $activeLoansGiven,
            'loans_given_activity' => $loansGivenActivity,
            'budget_performance' => $budgetPerformance,
            'insights' => $insights,
            'investment_income' => $investmentIncome,
            'total_interest_income' => $totalInterestIncome,
            'loan_given_interest_income' => $loanGivenInterestIncome,
            'loans_given_stats' => $loansGivenStats,
            'sacco'               => $saccoSummary,
            'retirement'          => $retirementSummary,

        ];
    }
    /**
     * Sacco position as at $endDate, plus activity inside the period.
     * Returns null when the user has no sacco or it opened after $endDate.
     */
    private function getSaccoSummary(User $user, Carbon $startDate, Carbon $endDate): ?array
    {
        $sacco = Sacco::withoutGlobalScopes()->where('user_id', $user->id)->first();

        if (! $sacco || $sacco->opening_date->gt($endDate)) {
            return null;
        }

        $entries = SaccoEntry::withoutGlobalScopes()
            ->where('sacco_id', $sacco->id)
            ->whereDate('period_date', '<=', $endDate->toDateString())
            ->get();

        $inPeriod = $entries->filter(
            fn($e) => Carbon::parse($e->period_date)->between($startDate, $endDate)
        );

        $ledgers = [];
        foreach (Sacco::LEDGERS as $key => $label) {
            $ledgers[$key] = [
                'label'   => $label,
                'balance' => (float)$sacco->{'opening_' . $key} + (float)$entries->where('ledger', $key)->sum('amount'),
            ];
        }

        // Loans disbursed by $endDate. A loan that had already been refinanced
        // by then is superseded by its replacement and not counted twice.
        $loans = SaccoLoan::withoutGlobalScopes()
            ->where('sacco_id', $sacco->id)
            ->whereDate('disbursed_date', '<=', $endDate->toDateString())
            ->get();

        $payments = SaccoLoanPayment::withoutGlobalScopes()
            ->whereIn('sacco_loan_id', $loans->pluck('id'))
            ->whereDate('period_date', '<=', $endDate->toDateString())
            ->get();

        $paymentsByLoan = $payments->groupBy('sacco_loan_id');
        $supersededIds  = $loans->pluck('refinanced_from_id')->filter();

        $loanRows = $loans
            ->reject(fn($l) => $supersededIds->contains($l->id))
            ->map(fn($l) => [
                'name'        => $l->name,
                'principal'   => (float)$l->principal,
                'outstanding' => max(0, (float)$l->principal - (float)$paymentsByLoan->get($l->id, collect())->sum('principal_portion')),
                'instalment'  => (float)$l->instalment,
                'term_months' => (int)$l->term_months,
                'paid_count'  => $paymentsByLoan->get($l->id, collect())->count(),
            ])
            ->filter(fn($l) => $l['outstanding'] > 0.005)
            ->values();

        $loansOutstanding = (float)$loanRows->sum('outstanding');

        $periodPayments = $payments->filter(
            fn($p) => Carbon::parse($p->period_date)->between($startDate, $endDate)
        );

        $depositsBalance = $ledgers['deposits']['balance'];

        return [
            'name'             => $sacco->name,
            'ledgers'          => $ledgers,
            'loans'            => $loanRows->all(),
            'loans_outstanding' => $loansOutstanding,
            'net_position'     => array_sum(array_column($ledgers, 'balance')) - $loansOutstanding,
            'borrowing_power'  => max(0, $depositsBalance * (float)$sacco->borrowing_multiple - $loansOutstanding),
            'period' => [
                'deposits_added'   => (float)$inPeriod->where('kind', 'contribution')->sum('amount'),
                'dividends'        => (float)$inPeriod->where('kind', 'dividend')->sum('amount'),
                'withdrawals'      => abs((float)$inPeriod->whereIn('kind', ['withdrawal', 'charges'])->sum('amount')),
                'loan_repaid'      => (float)$periodPayments->sum('amount'),
                'loan_interest'    => (float)$periodPayments->sum('interest_portion'),
                'loan_principal'   => (float)$periodPayments->sum('principal_portion'),
            ],
        ];
    }

    /**
     * Retirement funds (NSSF / provident) as at $endDate, plus period contributions.
     * Funds whose opening balance is dated after $endDate are skipped, because
     * the balance at $endDate can't be known.
     */
    private function getRetirementSummary(User $user, Carbon $startDate, Carbon $endDate): ?array
    {
        $funds = RetirementFund::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->whereDate('opening_balance_date', '<=', $endDate->toDateString())
            ->orderBy('name')
            ->get();

        if ($funds->isEmpty()) {
            return null;
        }

        $entries = RetirementEntry::withoutGlobalScopes()
            ->whereIn('retirement_fund_id', $funds->pluck('id'))
            ->whereDate('period_date', '<=', $endDate->toDateString())
            ->get()
            ->groupBy('retirement_fund_id');

        $rows = $funds->map(function ($fund) use ($entries, $startDate, $endDate) {
            $all      = $entries->get($fund->id, collect());
            $inPeriod = $all->filter(fn($e) => Carbon::parse($e->period_date)->between($startDate, $endDate));

            $sum = fn($c, $f) => (float)$c->sum($f);

            return [
                'name'      => $fund->name,
                'type'      => $fund->type === 'nssf' ? 'NSSF' : 'Provident',
                'employee'  => $sum($inPeriod, 'employee_amount'),
                'employer'  => $sum($inPeriod, 'employer_amount'),
                'voluntary' => $sum($inPeriod, 'voluntary_amount'),
                'interest'  => $sum($inPeriod, 'interest_amount'),
                'balance'   => (float)$fund->opening_balance
                    + $sum($all, 'employee_amount') + $sum($all, 'employer_amount')
                    + $sum($all, 'voluntary_amount') + $sum($all, 'interest_amount'),
            ];
        })->values();

        return [
            'funds' => $rows->all(),
            'total' => [
                'employee'  => (float)$rows->sum('employee'),
                'employer'  => (float)$rows->sum('employer'),
                'voluntary' => (float)$rows->sum('voluntary'),
                'interest'  => (float)$rows->sum('interest'),
                'balance'   => (float)$rows->sum('balance'),
            ],
        ];
    }

    /**
     * Interest recognised in the period, attributed to the date it was booked
     * (each payment's interest_portion on its payment_date) — the same rule the
     * Budget page and Loans Given dashboard use, so all three always agree and
     * a loan closing later doesn't drag earlier months' interest into the
     * closing month.
     *
     * Plus any closed-loan interest that was never attached to a payment row
     * (legacy loans), attributed to the month the loan closed.
     */
    private function getLoanGivenInterestIncome(User $user, Carbon $startDate, Carbon $endDate): float
    {
        $allPayments = LoanGivenPayment::where('user_id', $user->id)->get();

        $recognizedByLoan = $allPayments
            ->groupBy('loan_given_id')
            ->map(fn($g) => (float)$g->sum('interest_portion'));

        $paymentInterest = (float)$allPayments
            ->filter(fn($p) => Carbon::parse($p->payment_date)->between($startDate, $endDate))
            ->sum('interest_portion');

        $residualInterest = (float)LoanGiven::where('user_id', $user->id)
            ->where('status', 'paid')
            ->whereBetween('repaid_date', [$startDate, $endDate])
            ->get()
            ->sum(fn($l) => max(0, (float)$l->interest_amount - ($recognizedByLoan[$l->id] ?? 0)));

        return $paymentInterest + $residualInterest;
    }
    /**
     * Loans-given stats for an arbitrary period. Delegates to LoanBookStatsService
     * so reports and the Loans Given page always use the same rules.
     * Outstanding is the current snapshot, not period-based.
     */
    private function getLoansGivenStats(User $user, Carbon $startDate, Carbon $endDate): array
    {
        $loans    = LoanGiven::where('user_id', $user->id)->get();
        $payments = LoanGivenPayment::where('user_id', $user->id)->get();

        $stats = app(LoanBookStatsService::class)->compute($loans, $payments, $startDate, $endDate);

        $closedCount = $loans->where('status', 'paid')
            ->filter(fn($l) => $l->repaid_date && Carbon::parse($l->repaid_date)->between($startDate, $endDate))
            ->count();

        return [
            'principal_disbursed' => (float)$stats['totalPrincipal'],
            'cash_collected'      => (float)$stats['totalReceivedAllTime'], // period-filtered despite the name
            'repaid_closed'       => (float)$stats['totalRepaid'],
            'closed_count'        => $closedCount,
            'interest_earned'     => (float)$stats['totalInterest'],
            'transaction_costs'   => (float)$stats['totalTransactionCosts'], // disbursement + remittance
            'referrer_cut'        => (float)$stats['referrerCost'],          // paid + owed
            'net_interest'        => (float)$stats['netInterest'],
            'avg_interest_rate'   => (float)$stats['avgInterestRate'],
            'disbursed_count'     => $stats['disbursedCount'],
            'repaid_count'        => $stats['repaidCount'],
            'repayment_rate'      => (float)$stats['repaymentRate'],
            'outstanding'         => (float)$stats['totalOutstanding'],
        ];
    }

    /**
     * Calculate interest earned on savings/investment accounts during the period,
     * broken down per account. Interest is identified by category name 'Interest',
     * matching the convention used in StatementDataService::computeBalanceAt().
     *
     * Returns:
     *   [
     *       'total'    => float,
     *       'accounts' => [ ['name' => string, 'amount' => float], ... ]  // only accounts with amount > 0
     *   ]
     */
    private function getInvestmentIncome(User $user, Carbon $startDate, Carbon $endDate): array
    {
        $savingsAccounts = Account::where('user_id', $user->id)
            ->where('type', 'savings')
            ->where('is_active', true)
            ->get();

        if ($savingsAccounts->isEmpty()) {
            return ['total' => 0.0, 'accounts' => []];
        }

        $interestByAccount = Transaction::whereIn('account_id', $savingsAccounts->pluck('id'))
            ->whereBetween('date', [$startDate->copy()->startOfDay(), $endDate->copy()->endOfDay()])
            ->whereHas('category', fn($q) => $q->where('name', 'Interest'))
            ->selectRaw('account_id, SUM(amount) as total')
            ->groupBy('account_id')
            ->pluck('total', 'account_id');

        $accounts = $savingsAccounts
            ->map(fn($account) => [
                'name' => $account->name,
                'amount' => (float)($interestByAccount[$account->id] ?? 0),
            ])
            ->filter(fn($a) => $a['amount'] > 0)
            ->sortByDesc('amount')
            ->values()
            ->all();

        return [
            'total' => (float)$interestByAccount->sum(),
            'accounts' => $accounts,
        ];
    }

    private function unpaidReferrerCommission(User $user)
    {
        return LoanGivenPayment::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->whereNull('referrer_payout_id')
            ->where('referrer_commission_kept', false)
            ->where('referrer_commission', '>', 0)
            ->whereHas('loanGiven', fn ($q) => $q->withoutGlobalScopes()->whereNotNull('referrer_id'));
    }

    public function getReferrerShareOwed(User $user, Carbon $startDate, Carbon $endDate): float
    {
        return (float) $this->unpaidReferrerCommission($user)
            ->whereBetween('payment_date', [$startDate->toDateString(), $endDate->toDateString()])
            ->sum('referrer_commission');
    }

    public function getReferrerShareOwedByMonth(User $user, int $year): array
    {
        $byMonth = array_fill(1, 12, 0.0);

        $this->unpaidReferrerCommission($user)
            ->whereYear('payment_date', $year)
            ->get(['payment_date', 'referrer_commission'])
            ->each(function ($p) use (&$byMonth) {
                $byMonth[Carbon::parse($p->payment_date)->month] += (float) $p->referrer_commission;
            });

        return $byMonth;
    }

    /**
     * Calculate what a savings account's balance was at a specific point in time
     * by taking current_balance and reversing transactions that occurred after $asAtDate.
     */
    private function getSavingsBalanceAsAt(User $user, Carbon $asAtDate): float
    {
        $savingsAccounts = Account::where('user_id', $user->id)
            ->where('type', 'savings')
            ->where('is_active', true)
            ->whereRaw("LOWER(name) LIKE '%etica%'")
            ->get();

        if ($savingsAccounts->isEmpty()) {
            return 0.0;
        }

        $savingsAccountIds = $savingsAccounts->pluck('id');
        $currentSavingsTotal = $savingsAccounts->sum('current_balance');

        // Pull all transactions on these accounts after asAtDate in one query
        $txAfter = Transaction::where('user_id', $user->id)
            ->whereIn('account_id', $savingsAccountIds)
            ->where('date', '>', $asAtDate->copy()->endOfDay())
            ->with('category')
            ->get();

        // Income transactions, "Client Funds" liability transactions, AND
        // "Loan Receipt" liability transactions all increase the account balance
        // in Account::updateBalance() (loan_disbursements is added unconditionally
        // there, not gated by category type), so all three must be reversed the
        // same way here — matching updateBalance()'s forward logic exactly.
        $incomingAfter = $txAfter
            ->filter(fn($t) => $t->category->type === 'income'
                || $t->category->name === 'Client Funds'
                || $t->category->name === 'Loan Receipt')
            ->sum('amount');

        $outgoingAfter = $txAfter
            ->filter(fn($t) => $t->category->type === 'expense')
            ->sum('amount');

        // "Balance Adjustment" is added into current_balance unconditionally in
        // updateBalance() (regardless of category type, via balance_adjustments),
        // separate from the income/expense buckets above — so it needs its own
        // reversal term with its own (possibly negative) signed amount.
        $balanceAdjustmentsAfter = $txAfter
            ->filter(fn($t) => $t->category->name === 'Balance Adjustment')
            ->sum('amount');

        $transfersInAfter = Transfer::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->whereIn('to_account_id', $savingsAccountIds)
            ->where('date', '>', $asAtDate->copy()->endOfDay())
            ->sum('amount');

        $transfersOutAfter = Transfer::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->whereIn('from_account_id', $savingsAccountIds)
            ->where('date', '>', $asAtDate->copy()->endOfDay())
            ->sum('amount');

        $balanceAsAt = $currentSavingsTotal
            - $incomingAfter
            + $outgoingAfter
            - $transfersInAfter
            + $transfersOutAfter
            - $balanceAdjustmentsAfter;

        return max(0, $balanceAsAt);
    }
    /**
     * True for the dedicated Etica savings account only. Client-fund netting
     * and the shortfall diagnostic are scoped to Etica specifically, NOT to
     * every account of type 'savings' — a second savings-type account (e.g.
     * a separate MMF/investment account) must never be netted against the
     * same global client-fund obligation, or that liability gets subtracted
     * once per matching account instead of once, total.
     */
    private function isEticaAccount(Account $account): bool
    {
        return $account->type === 'savings'
            && str_contains(strtolower($account->name), 'etica');
    }

    /**
     * Calculate what a single account's balance was at a specific point in time
     * by taking current_balance and reversing transactions/transfers that
     * occurred after $asAtDate.
     */
    private function getAccountBalanceAsAt(Account $account, Carbon $asAtDate): float
    {
        $currentBalance = (float)$account->current_balance;

        $txAfter = Transaction::where('user_id', $account->user_id)
            ->where('account_id', $account->id)
            ->where('date', '>', $asAtDate->copy()->endOfDay())
            ->with('category')
            ->get();

        // See getSavingsBalanceAsAt() above — must mirror what
        // Account::updateBalance() adds forward, including 'Loan Receipt'
        // (liability type, previously missing here) so a loan disbursed after
        // $asAtDate doesn't stay baked into the reconstructed historical balance.
        $incomingAfter = $txAfter
            ->filter(fn($t) => $t->category->type === 'income'
                || $t->category->name === 'Client Funds'
                || $t->category->name === 'Loan Receipt')
            ->sum('amount');

        $outgoingAfter = $txAfter
            ->filter(fn($t) => $t->category->type === 'expense')
            ->sum('amount');

        // See getSavingsBalanceAsAt() above — 'Balance Adjustment' is added
        // unconditionally in updateBalance(), independent of category type,
        // and needs the same unconditional reversal here (previously missing).
        $balanceAdjustmentsAfter = $txAfter
            ->filter(fn($t) => $t->category->name === 'Balance Adjustment')
            ->sum('amount');

        $transfersInAfter = Transfer::withoutGlobalScopes()
            ->where('user_id', $account->user_id)
            ->where('to_account_id', $account->id)
            ->where('date', '>', $asAtDate->copy()->endOfDay())
            ->sum('amount');

        $transfersOutAfter = Transfer::withoutGlobalScopes()
            ->where('user_id', $account->user_id)
            ->where('from_account_id', $account->id)
            ->where('date', '>', $asAtDate->copy()->endOfDay())
            ->sum('amount');

        $balanceAsAt = $currentBalance
            - $incomingAfter
            + $outgoingAfter
            - $transfersInAfter
            + $transfersOutAfter
            - $balanceAdjustmentsAfter;

        return $balanceAsAt; // no max(0,...) here — non-savings accounts can legitimately be negative
    }


    /**
     * Get loan payment transactions in a period
     */
    private function getLoanPaymentsInPeriod(User $user, Carbon $startDate, Carbon $endDate): array
    {
        // Source from LoanPayment (the authoritative record created by
        // LoanController::recordPayment()) rather than matching transactions
        // by category name. A transaction tagged "Loan Repayment" is not
        // necessarily tied to a tracked Loan — e.g. a manual/duplicate entry,
        // or one whose transaction date drifted from the loan's actual
        // payment_date — and matching by name alone caused this section to
        // report repayments that don't correspond to anything on the Loans
        // page.
        $payments = LoanPayment::where('user_id', $user->id)
            ->whereBetween('payment_date', [
                $startDate->toDateString(),
                $endDate->toDateString(),
            ])
            ->with('loan')
            ->get();

        return [
            'count' => $payments->count(),
            'total' => $payments->sum('amount'),
            'items' => $payments->map(fn($p) => [
                'date' => Carbon::parse($p->payment_date)->format('M d, Y'),
                'description' => 'Repayment to ' . ($p->loan->source ?? 'loan'),
                'amount' => $p->amount,
            ])->values()->toArray(),
        ];
    }

    /**
     * Get loans that were completely repaid during the period
     */
    private function getLoansRepaidInPeriod(User $user, Carbon $startDate, Carbon $endDate): array
    {
        $repaidLoans = Loan::where('user_id', $user->id)
            ->where('status', 'paid')
            ->whereBetween('repaid_date', [$startDate, $endDate])
            ->get();

        return [
            'count' => $repaidLoans->count(),
            'total' => $repaidLoans->sum('total_amount'),
            'principal_total' => $repaidLoans->sum('principal_amount'),
            'items' => $repaidLoans->map(fn($loan) => [
                'source' => $loan->source,
                'principal' => $loan->principal_amount,
                'total' => $loan->total_amount,
                'repaid_date' => Carbon::parse($loan->repaid_date)->format('M d, Y'),
            ])->values()->toArray(),
        ];
    }

    /**
     * Generate actionable insights from transaction data
     */
    private function generateInsights(User $user, $transactions, Carbon $startDate, Carbon $endDate, string $type): array
    {
        $insights = [];

        $days = $startDate->diffInDays($endDate) + 1;
        $totalExpenses = $transactions->filter(fn($t) => $t->category->type === 'expense')->sum('amount');
        $income = $transactions->filter(fn($t) => $t->category->type === 'income')->sum('amount');
        $avgDaily = $days > 0 ? $totalExpenses / $days : 0;

        $insights[] = [
            'icon' => '📊',
            'title' => 'Average Daily Spending',
            'value' => '' . number_format($avgDaily, 0),
            'description' => 'You spent an average of ' . number_format($avgDaily, 0) . ' per day',
        ];

        $periodLabel = match ($type) {
            'annual' => 'year',
            'monthly' => 'month',
            default => 'period',
        };

        if ($type === 'annual') {
            $prevStart = $startDate->copy()->subYear();
            $prevEnd   = $endDate->copy()->subYear();
        } else {
            $prevStart = $startDate->copy()->subMonthNoOverflow();
            $prevEnd   = $endDate->copy()->subMonthNoOverflow();
        }

        $prevTransactions = $this->getFilteredTransactions($user, $prevStart, $prevEnd);
        $prevExpenses = $prevTransactions->filter(fn($t) => $t->category->type === 'expense')->sum('amount');

        $change = $totalExpenses - $prevExpenses;
        $changePercent = $prevExpenses > 0 ? (($change / $prevExpenses) * 100) : 0;

        if ($change > 0) {
            $insights[] = [
                'icon' => '📈',
                'title' => 'Spending Increased',
                'value' => '+' . number_format($changePercent, 1) . '%',
                'description' => 'You spent ' . number_format($change, 0) . ' more than last ' . $periodLabel,
                'trend' => 'up',
            ];
        } elseif ($change < 0) {
            $insights[] = [
                'icon' => '📉',
                'title' => 'Spending Decreased',
                'value' => number_format($changePercent, 1) . '%',
                'description' => 'You spent ' . number_format(abs($change), 0) . ' less than last ' . $periodLabel,
                'trend' => 'down',
            ];
        }

        $biggestExpense = $transactions
            ->filter(fn($t) => $t->category->type === 'expense')
            ->sortByDesc('amount')
            ->first();

        if ($biggestExpense) {
            $insights[] = [
                'icon' => '💸',
                'title' => 'Biggest Expense',
                'value' => '' . number_format($biggestExpense->amount, 0),
                'description' => $biggestExpense->description . ' (' . $biggestExpense->category->name . ')',
            ];
        }

        if ($income > 0) {
            $savingsRate = (($income - $totalExpenses) / $income) * 100;
            $insights[] = [
                'icon' => $savingsRate > 20 ? '🎯' : '⚠️',
                'value' => number_format($savingsRate, 1) . '%',
                'title' => 'Surplus Rate',
                'description' => $savingsRate > 20
                    ? "Great! You're generating a strong surplus"
                    : 'Consider reducing expenses to improve your surplus rate',
            ];
        }

        return $insights;
    }


    public function getSalarySavingsRate(User $user, Carbon $startDate, Carbon $endDate): array
    {
        $salaryTransactions = Transaction::where('user_id', $user->id)
            ->whereBetween('date', [$startDate->copy()->startOfDay(), $endDate->copy()->endOfDay()])
            ->whereHas('category', fn($q) => $q->where('name', 'like', '%salary%'))
            ->where('amount', '>=', self::MIN_SALARY_AMOUNT_FOR_SAVINGS_RATE)
            ->with(['category', 'account'])
            ->orderBy('date')
            ->get();

        if ($salaryTransactions->isEmpty()) {
            return [];
        }

        $savingsAccountIds = Account::where('user_id', $user->id)
            ->where('type', 'savings')
            ->where('is_active', true)
            ->pluck('id');

        $results = [];

        foreach ($salaryTransactions as $salary) {
            $salaryDate = Carbon::parse($salary->date);
            $windowEnd = $salaryDate->copy()->addHours(self::SALARY_TO_SAVINGS_WINDOW_HOURS);

            // Client-fund transfers are excluded — that money was never the
            // user's own salary savings, so it shouldn't count as "saved".
            $transferredToSavings = Transfer::withoutGlobalScopes()
                ->where('user_id', $user->id)
                ->whereIn('to_account_id', $savingsAccountIds)
                ->where('is_client_fund', false)
                ->whereBetween('date', [
                    $salaryDate->toDateTimeString(),
                    $windowEnd->toDateTimeString(),
                ])
                ->sum('amount');

            // Net out any money pulled back OUT of savings within a wider window
            // (8 days from the salary date) — a same-week reversal means the
            // salary was never really "saved". Client-fund withdrawals are
            // excluded too — pulling a client's money back out isn't the user
            // reversing their own savings decision.
            $reversalWindowEnd = $salaryDate->copy()->addDays(self::SAVINGS_REVERSAL_WINDOW_DAYS);

            $transferredFromSavings = Transfer::withoutGlobalScopes()
                ->where('user_id', $user->id)
                ->whereIn('from_account_id', $savingsAccountIds)
                ->where('is_client_fund', false)
                ->whereBetween('date', [
                    $salaryDate->toDateTimeString(),
                    $reversalWindowEnd->toDateTimeString(),
                ])
                ->sum('amount');

            $netSaved = max(0, $transferredToSavings - $transferredFromSavings);

            $results[] = [
                'salary_date' => $salaryDate->format('M d, Y'),
                'salary_amount' => (float)$salary->amount,
                'saved_amount' => (float)$netSaved,
                'gross_saved_amount' => (float)$transferredToSavings,
                'reversed_amount' => (float)$transferredFromSavings,
                'savings_percentage' => $salary->amount > 0
                    ? round(($netSaved / $salary->amount) * 100, 1)
                    : 0,
            ];
        }

        return $results;
    }
    /**
     * Public: the amount of savings actually OWNED right now — i.e. the
     * Etica savings account's current balance, net of the FULL amount
     * currently owed to every client. This is the live/"as of now" version
     * of $ownedSavings inside generateReport(), which feeds that report's
     * "Savings Accounts" line and its net worth figure. It reuses the exact
     * same two private helpers (getSavingsBalanceAsAt / getClientFundsBalanceAsAt),
     * evaluated as-at right now, so there is only one calculation of "what
     * savings are actually mine" in the codebase.
     *
     * Any screen showing a savings total OUTSIDE of a generated report (e.g.
     * DashboardController) must call this rather than summing accounts'
     * current_balance directly. Summing current_balance for type='savings'
     * counts money sitting in Etica that is actually owed to clients as if
     * it were the user's own — the same category of bug documented at
     * length on getClientFundsBalanceAsAt() and $ownedSavings above.
     *
     * No max(0, ...) clamp on the final result, matching $ownedSavings in
     * generateReport(): getSavingsBalanceAsAt() itself is already floored at
     * 0, but if what's owed to clients exceeds that, the shortfall is a real
     * deficit and should show as negative rather than being hidden.
     *
     * Same single-Etica-account assumption as the rest of this file (see
     * isEticaAccount()): only the Etica-named savings account is netted
     * against the client-fund total. A second, non-Etica savings-type
     * account would not be included in this figure at all — consistent with
     * getSavingsBalanceAsAt(), which only ever queries accounts whose name
     * contains "etica".
     */
    public function getOwnedSavingsBalance(User $user): float
    {
        $now = Carbon::now();

        $savingsBalance   = $this->getSavingsBalanceAsAt($user, $now);
        $totalClientFunds = $this->getClientFundsBalanceAsAt($user, $now);

        return $savingsBalance - $totalClientFunds;
    }

    /**
     * Expenses that reduce savings interest: expense transactions on the active
     * savings accounts, as on the account page, minus anything that isn't a
     * cost of saving or is already deducted from loan interest.
     */
    private function savingsCostsQuery(User $user, Carbon $startDate, Carbon $endDate): Builder
    {
        $savingsAccountIds = Account::where('user_id', $user->id)
            ->where('type', 'savings')
            ->where('is_active', true)
            ->pluck('id');

        $disbursementIds = LoanGiven::where('user_id', $user->id)
            ->whereNotNull('disbursement_transaction_id')
            ->pluck('disbursement_transaction_id');

        $excludedCategories = array_merge(
            self::NON_SPENDING_CATEGORY_NAMES, // e.g. money lent out is not a cost
            ['Referrer Commission']            // counted as the loans' referrer share
        );

        return Transaction::whereIn('account_id', $savingsAccountIds)
            ->whereBetween('date', [$startDate, $endDate])
            ->whereHas('category', fn($q) => $q->where('type', 'expense')
                ->whereNotIn('name', $excludedCategories))
            ->where(fn($q) => $q->whereNull('payment_method')
                ->orWhere('payment_method', '!=', 'Client Fund'))
            // Fees on loan disbursements are already in the loan costs.
            ->where(fn($q) => $q->whereNull('fee_for_transaction_id')
                ->orWhereNotIn('fee_for_transaction_id', $disbursementIds));
    }

    /**
     * Public summary of interest income for an arbitrary period — savings
     * account interest plus interest earned on loans given, gross and net of
     * savings expenses, loan transaction costs and referrer share. Used by screens (e.g. Reports index) that want this
     * figure without generating a full report via generateReport().
     *
     * Returns:
     *   [
     *       'total'                => float,  // gross
     *       'savings_interest'     => float,
     *       'loan_given_interest'  => float,
     *       'savings_costs'        => float,
     *       'loan_costs'           => float,
     *       'referrer_share'       => float,
     *       'deductions'           => float,
     *       'savings_net'          => float,
     *       'loan_net'             => float,
     *       'net'                  => float,
     *   ]
     */
    public function getInterestIncomeSummary(User $user, Carbon $startDate, Carbon $endDate): array
    {
        $savingsInterest = (float)$this->getInvestmentIncome($user, $startDate, $endDate)['total'];
        $loanGivenInterest = $this->getLoanGivenInterestIncome($user, $startDate, $endDate);

        $from = $startDate->copy()->startOfDay();
        $to = $endDate->copy()->endOfDay();

        $savingsCosts = (float)$this->savingsCostsQuery($user, $from, $to)->sum('amount');

        // Same cost and referrer rules as the Loans Given page.
        $loanStats = $this->getLoansGivenStats($user, $from, $to);
        $loanCosts = $loanStats['transaction_costs'];
        $referrerShare = $loanStats['referrer_cut'];

        $gross = $savingsInterest + $loanGivenInterest;
        $deductions = $savingsCosts + $loanCosts + $referrerShare;

        return [
            'total' => $gross,
            'savings_interest' => $savingsInterest,
            'loan_given_interest' => $loanGivenInterest,
            'savings_costs' => $savingsCosts,
            'loan_costs' => $loanCosts,
            'referrer_share' => $referrerShare,
            'deductions' => $deductions,
            'savings_net' => $savingsInterest - $savingsCosts,
            'loan_net' => $loanGivenInterest - $loanCosts - $referrerShare,
            'net' => $gross - $deductions,
        ];
    }

    /**
     * Interest income for every calendar month from $from to $to, keyed 'Y-m'.
     * Same rules as getInterestIncomeSummary() (see getInvestmentIncome(),
     * getLoanGivenInterestIncome() and LoanBookStatsService::compute(); change
     * them together), but the number of queries stays the same however many
     * months are requested.
     */
    public function getMonthlyInterestIncome(User $user, Carbon $from, Carbon $to): array
    {
        $start = $from->copy()->startOfMonth();
        $end = $to->copy()->endOfMonth();
        $monthKey = fn($date) => Carbon::parse($date)->format('Y-m');

        $savingsAccountIds = Account::where('user_id', $user->id)
            ->where('type', 'savings')
            ->where('is_active', true)
            ->pluck('id');

        // Summed per day in SQL, then rolled up to months here, which avoids
        // database-specific date functions.
        $savingsByMonth = Transaction::whereIn('account_id', $savingsAccountIds)
            ->whereBetween('date', [$start, $end])
            ->whereHas('category', fn($q) => $q->where('name', 'Interest'))
            ->selectRaw('date, SUM(amount) as total')
            ->groupBy('date')
            ->toBase()
            ->get()
            ->groupBy(fn($row) => $monthKey($row->date))
            ->map(fn($g) => (float)$g->sum('total'));

        // All payments are needed: a loan's residual depends on every payment
        // ever made on it, including ones outside this window.
        $allPayments = LoanGivenPayment::where('user_id', $user->id)->get();

        $recognizedByLoan = $allPayments
            ->groupBy('loan_given_id')
            ->map(fn($g) => (float)$g->sum('interest_portion'));

        $paymentInterestByMonth = $allPayments
            ->filter(fn($p) => Carbon::parse($p->payment_date)->between($start, $end))
            ->groupBy(fn($p) => $monthKey($p->payment_date))
            ->map(fn($g) => (float)$g->sum('interest_portion'));

        $residualInterestByMonth = LoanGiven::where('user_id', $user->id)
            ->where('status', 'paid')
            ->whereBetween('repaid_date', [$start, $end])
            ->get()
            ->groupBy(fn($l) => $monthKey($l->repaid_date))
            ->map(fn($g) => (float)$g->sum(
                fn($l) => max(0, (float)$l->interest_amount - ($recognizedByLoan[$l->id] ?? 0))
            ));

        // ── Deductions ────────────────────────────────────────────────────
        $sumByMonth = fn(Builder $query) => $query
            ->selectRaw('date, SUM(amount) as total')
            ->groupBy('date')
            ->toBase()
            ->get()
            ->groupBy(fn($row) => $monthKey($row->date))
            ->map(fn($g) => (float)$g->sum('total'));

        $savingsCostsByMonth = $sumByMonth($this->savingsCostsQuery($user, $start, $end));

        // Disbursement fees belong to the month the loan went out.
        $disbursed = LoanGiven::where('user_id', $user->id)
            ->whereBetween('disbursed_date', [$start, $end])
            ->whereNotNull('disbursement_transaction_id')
            ->get();

        $feeByDisbursement = Transaction::where('is_transaction_fee', true)
            ->whereIn('fee_for_transaction_id', $disbursed->pluck('disbursement_transaction_id'))
            ->selectRaw('fee_for_transaction_id, SUM(amount) as fee')
            ->groupBy('fee_for_transaction_id')
            ->pluck('fee', 'fee_for_transaction_id');

        $disbursementFeesByMonth = $disbursed
            ->groupBy(fn($l) => $monthKey($l->disbursed_date))
            ->map(fn($g) => (float)$g->sum(
                fn($l) => (float)($feeByDisbursement[$l->disbursement_transaction_id] ?? 0)
            ));

        // Referrer-float transfer fees, by transfer date.
        $remittanceFeesByMonth = LoanGiven::where('user_id', $user->id)->exists()
            ? $sumByMonth(Transaction::where('is_transaction_fee', true)
                ->whereNotNull('transfer_id')
                ->whereIn('account_id', Account::withoutGlobalScopes()
                    ->where('user_id', $user->id)
                    ->where('type', 'referrer_float')
                    ->pluck('id'))
                ->whereBetween('date', [$start, $end]))
            : collect();

        // Referrer share (paid and owed, not kept), by payment date.
        $referrerShareByMonth = $allPayments
            ->filter(fn($p) => Carbon::parse($p->payment_date)->between($start, $end)
                && !$p->referrer_commission_kept)
            ->groupBy(fn($p) => $monthKey($p->payment_date))
            ->map(fn($g) => (float)$g->sum('referrer_commission'));

        $months = [];

        for ($month = $start->copy(); $month->lte($end); $month->addMonth()) {
            $key = $month->format('Y-m');
            $savings = $savingsByMonth[$key] ?? 0.0;
            $loans = ($paymentInterestByMonth[$key] ?? 0.0) + ($residualInterestByMonth[$key] ?? 0.0);

            $savingsCosts = $savingsCostsByMonth[$key] ?? 0.0;
            $loanCosts = ($disbursementFeesByMonth[$key] ?? 0.0) + ($remittanceFeesByMonth[$key] ?? 0.0);
            $referrerShare = $referrerShareByMonth[$key] ?? 0.0;
            $deductions = $savingsCosts + $loanCosts + $referrerShare;

            $months[$key] = [
                'total' => $savings + $loans,
                'savings_interest' => $savings,
                'loan_given_interest' => $loans,
                'savings_costs' => $savingsCosts,
                'loan_costs' => $loanCosts,
                'referrer_share' => $referrerShare,
                'deductions' => $deductions,
                'savings_net' => $savings - $savingsCosts,
                'loan_net' => $loans - $loanCosts - $referrerShare,
                'net' => $savings + $loans - $deductions,
            ];
        }

        return $months;
    }

    /**
     * Calculate what a user's outstanding client funds balance was at a specific
     * point in time — i.e. the true total still owed to every client, reconstructed
     * directly from amount_received rather than off today's ClientFund::$balance.
     *
     * Why not just use $fund->balance (received - amount_spent - profit)?
     * Because ClientFund::updateBalance() folds "borrowed for personal use"
     * (recordBorrowed() / reconcileBorrowed()) into amount_spent exactly the
     * same way it folds in a genuine business expense. Borrowing doesn't
     * reduce what's owed to the client though — it converts part of the
     * obligation into a personal debt that still has to be physically repaid
     * (see ClientFundController::returnBorrowed()), and ClientFundController
     * already tracks that separately as "Borrowed (Unreturned)" — it just
     * never made it into this figure. Any caller that subtracts this from an
     * account balance (net worth, "excludes X" footnotes, the per-account
     * shortfall check) was silently treating unreturned borrowed money as if
     * it already belonged to the user.
     *
     * Only REAL expenses (is_borrowed = false) and profit actually reduce
     * what's owed; a 'return' transaction just moves cash back into place
     * and doesn't change the total obligation, which is why this formula
     * doesn't need to reference 'return' transactions at all — it's the same
     * total whether or not any given borrowed amount has since been returned.
     *
     * Because this method already treats unreturned borrowed money as still
     * owed, every caller downstream (net worth, the per-account shortfall
     * check, the "excludes X" footnotes) automatically gets the correct,
     * non-double-counted figure without needing any separate adjustment for
     * unreturned borrowing.
     *
     * This is now always the GLOBAL figure across every ClientFund record,
     * regardless of which account each fund is tagged to or was last traced
     * into. Previously this method accepted an optional $accountId and, when
     * given one, replayed each fund's tagged Transfers to work out which
     * account its cash currently sat in — used so Etica's shortfall check
     * only compared against the client funds specifically traceable into
     * Etica. That undercounted the real liability whenever client money had
     * moved to (or been spent from) another account without a tagged
     * Transfer recording it. Every caller now compares Etica (the only
     * account this report nets client funds against) against the FULL
     * amount owed to every client — see the $accountsAsAt loop and
     * $ownedSavings in generateReport().
     */
    private function getClientFundsBalanceAsAt(User $user, Carbon $asAtDate): float
    {
        $clientFunds = ClientFund::where('user_id', $user->id)
            ->where('received_date', '<=', $asAtDate)
            ->whereNotIn('status', ['cancelled'])
            ->with(['transactions' => function ($q) use ($asAtDate) {
                $q->whereIn('type', ['expense', 'profit'])
                    ->where('date', '<=', $asAtDate);
            }])
            ->get();

        return $clientFunds->sum(function ($fund) {
            $realExpenses = $fund->transactions
                ->where('type', 'expense')
                ->where('is_borrowed', false)
                ->sum('amount');

            $profitTaken = $fund->transactions
                ->where('type', 'profit')
                ->sum('amount');

            return max(0, (float)$fund->amount_received - $realExpenses - $profitTaken);
        });
    }

    private function getLoansGivenActivityInPeriod(User $user, Carbon $startDate, Carbon $endDate): array
    {
        $disbursed = LoanGiven::where('user_id', $user->id)
            ->whereBetween('disbursed_date', [$startDate->toDateString(), $endDate->toDateString()])
            ->get();

        $payments = LoanGivenPayment::where('user_id', $user->id)
            ->whereBetween('payment_date', [$startDate->toDateString(), $endDate->toDateString()])
            ->with('loanGiven')
            ->get();

        $closedInPeriod = LoanGiven::where('user_id', $user->id)
            ->where('status', 'paid')
            ->whereBetween('repaid_date', [$startDate, $endDate])
            ->get();

        return [
            'disbursed_count' => $disbursed->count(),
            'disbursed_total' => $disbursed->sum(fn($l) => $l->original_principal),
            'repayments_count' => $payments->count(),
            'repayments_total' => $payments->sum('amount'),
            'closed_count' => $closedInPeriod->count(),
            'principal_recovered' => $closedInPeriod->sum('principal_amount'),
            'interest_earned' => $closedInPeriod->sum('interest_amount'),
            'items' => $closedInPeriod->map(fn($l) => [
                'borrower' => $l->borrower_name,
                'principal' => $l->principal_amount,
                'interest' => $l->interest_amount,
                'repaid_date' => Carbon::parse($l->repaid_date)->format('M d, Y'),
            ])->values()->toArray(),
        ];
    }

    /**
     * Direct ledger figure — mirrors ClientFundController::index()'s
     * $summary['total_borrowed'], but as-at a specific date rather than live.
     * Reads straight from ClientFundTransaction rather than reconstructing
     * from account balances, so it's unaffected by recordBorrowed()/
     * reconcileBorrowed() never touching Transaction/account balances.
     *
     * This is a display-only figure (the report's "Borrowed (Unreturned)"
     * line item) — it does not feed net worth, and it isn't patching a blind
     * spot in another calculation. getClientFundsBalanceAsAt() already
     * reconstructs the true amount still owed to the client (treating
     * unreturned borrowed money as still owed rather than as a real
     * expense), so that liability is already correctly embedded in
     * $totalClientFunds / client_funds_as_at independent of this method.
     */
    private function getUnreturnedBorrowedAsAt(User $user, Carbon $asAtDate): float
    {
        $userFundIds = ClientFund::where('user_id', $user->id)->pluck('id');

        $borrowedGross = ClientFundTransaction::whereIn('client_fund_id', $userFundIds)
            ->where('is_borrowed', true)
            ->where('date', '<=', $asAtDate)
            ->sum('amount');

        $returned = ClientFundTransaction::whereIn('client_fund_id', $userFundIds)
            ->where('type', 'return')
            ->where('date', '<=', $asAtDate)
            ->sum('amount');

        return max(0, $borrowedGross - $returned);
    }
}
