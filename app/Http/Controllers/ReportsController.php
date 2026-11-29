<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Transaction;
use App\Services\ReportDataService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ReportsController extends Controller
{
    private const NON_SPENDING_CATEGORY_NAMES = [
        'Loan Disbursement',
        'Loan Receipt',
        'Balance Adjustment',
        'Client Funds',
        'Rolling Funds',   // add this — mirrors BudgetController::EXCLUDED_ROLLING_FUND_CATEGORIES
    ];

    /**
     * Additional category names excluded from *income* only, mirrored
     * from BudgetController::index()'s $incomeCategories filter and
     * DashboardController::NON_INCOME_ONLY_CATEGORY_NAMES.
     */
    private const NON_INCOME_ONLY_CATEGORY_NAMES = [
        'Friend Loan Given',
        'Loan Recovery',
    ];

    public function index(Request $request)
    {
        $filter = $request->input('filter', 'this_month');
        $startDate = null;
        $endDate = null;
// Main date filter
        switch ($filter) {
            case 'this_month':
                $startDate = now()->startOfMonth();
                $endDate = now()->endOfMonth();
                break;
            case 'last_month':
                $lastMonth = now()->subMonthNoOverflow();
                $startDate = $lastMonth->copy()->startOfMonth();
                $endDate = $lastMonth->copy()->endOfMonth();
                break;
            case 'this_year':
                $startDate = now()->startOfYear();
                $endDate = now()->endOfYear();
                break;
            case 'last_year':
                $startDate = now()->subYear()->startOfYear();
                $endDate = now()->subYear()->endOfYear();
                break;
            case 'custom':
                $startDate = $request->input('start_date') ? Carbon::parse($request->input('start_date')) : now()->startOfMonth();
                $endDate = $request->input('end_date') ? Carbon::parse($request->input('end_date')) : now()->endOfMonth();
                break;
            default:
                $startDate = now()->startOfMonth();
                $endDate = now()->endOfMonth();
        }

        // 1. Spending by Category
        $spendingByCategory = $this->excludeNonSpendingCategories(
            $this->excludeClientFunds(
                Transaction::query()
                    ->join('categories', 'transactions.category_id', '=', 'categories.id')
                    ->select('categories.name', 'categories.type', DB::raw('SUM(transactions.amount) as total'))
                    ->whereBetween('transactions.date', [$startDate, $endDate])
                    ->where('transactions.user_id', auth()->id())
            )
        )
            ->groupBy('categories.id', 'categories.name', 'categories.type')
            ->orderByDesc('total')
            ->get();

        $expensesByCategory = $spendingByCategory->where('type', 'expense');
        $incomeByCategory = $spendingByCategory->where('type', 'income');

        // 2. Cash Flow Summary
        $totalIncome = $incomeByCategory->sum('total');
        $totalExpenses = $expensesByCategory->sum('total');
        $netCashFlow = $totalIncome - $totalExpenses;

        // 3. Top Spending Categories
        $topCategories = $expensesByCategory->take(5);

        // 4. Previous Period Comparison
        $previousStartDate = null;
        $previousEndDate = null;

        switch ($filter) {
            case 'this_month':
                $lastMonth = now()->subMonthNoOverflow();
                $previousStartDate = $lastMonth->copy()->startOfMonth();
                $previousEndDate = $lastMonth->copy()->endOfMonth();
                break;
            case 'last_month':
                $twoMonthsAgo = now()->subMonthsNoOverflow(2);
                $previousStartDate = $twoMonthsAgo->copy()->startOfMonth();
                $previousEndDate = $twoMonthsAgo->copy()->endOfMonth();
                break;
            case 'this_year':
                $previousStartDate = now()->subYear()->startOfYear();
                $previousEndDate = now()->subYear()->endOfYear();
                break;
            case 'last_year':
                $previousStartDate = now()->subYears(2)->startOfYear();
                $previousEndDate = now()->subYears(2)->endOfYear();
                break;
            case 'custom':
                // Same-length window immediately before the chosen range.
                $days = $startDate->copy()->startOfDay()->diffInDays($endDate->copy()->startOfDay()) + 1;
                $previousEndDate = $startDate->copy()->subDay()->endOfDay();
                $previousStartDate = $previousEndDate->copy()->subDays($days - 1)->startOfDay();
                break;
        }

        $previousIncome = 0.0;
        $previousExpenses = 0.0;
        $previousNet = 0.0;
        $previousInterest = 0.0;

        $reportDataService = app(ReportDataService::class);

        if ($previousStartDate) {
            $prev = $this->periodTotals($previousStartDate, $previousEndDate);
            $previousIncome = $prev['income'];
            $previousExpenses = $prev['expenses'];
            $previousNet = $previousIncome - $previousExpenses;

            $previousInterest = (float) $reportDataService->getInterestIncomeSummary(
                auth()->user(), $previousStartDate, $previousEndDate
            )['net'];
        }

        // Percentage change vs the previous period (null = nothing to compare to).
        $interestIncome = $reportDataService->getInterestIncomeSummary(
            auth()->user(), $startDate, $endDate
        );

        $incomeChange   = $previousStartDate ? $this->percentChange((float) $totalIncome, $previousIncome) : null;
        $expenseChange  = $previousStartDate ? $this->percentChange((float) $totalExpenses, $previousExpenses) : null;
        $netChange      = $previousStartDate ? $this->percentChange((float) $netCashFlow, $previousNet) : null;
        $interestChange = $previousStartDate ? $this->percentChange((float) $interestIncome['net'], $previousInterest) : null;

        // Get accounts for the FAB component
        $accounts = Account::where('user_id', Auth::id())
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
        $salarySavingsRate = $reportDataService->getSalarySavingsRate(
            auth()->user(), $startDate, $endDate
        );
        $referrerShareOwed = $reportDataService->getReferrerShareOwed(auth()->user(), $startDate, $endDate);
        $interestTrend = $this->interestTrend($reportDataService, $endDate);

        return view('reports.index', compact(
            'filter',
            'startDate',
            'endDate',
            'expensesByCategory',
            'incomeByCategory',
            'totalIncome',
            'totalExpenses',
            'netCashFlow',
            'topCategories',
            'previousIncome',
            'previousExpenses',
            'previousNet',
            'previousInterest',
            'incomeChange',
            'expenseChange',
            'netChange',
            'interestChange',
            'accounts',
            'salarySavingsRate',
            'interestIncome',
            'referrerShareOwed',
            'interestTrend'
        ));
    }

    /**
     * Income and expense totals for a period, using exactly the same
     * exclusions as the main report so the comparison is like-for-like.
     */
    private function periodTotals(Carbon $start, Carbon $end): array
    {
        $rows = $this->excludeNonSpendingCategories(
            $this->excludeClientFunds(
                Transaction::query()
                    ->join('categories', 'transactions.category_id', '=', 'categories.id')
                    ->select('categories.type', DB::raw('SUM(transactions.amount) as total'))
                    ->whereBetween('transactions.date', [$start, $end])
                    ->where('transactions.user_id', auth()->id())
            )
        )
            ->groupBy('categories.type')
            ->pluck('total', 'type');

        return [
            'income'   => (float) ($rows['income'] ?? 0),
            'expenses' => (float) ($rows['expense'] ?? 0),
        ];
    }

    /**
     * Monthly interest income for the 12 months ending with the selected
     * period (never past the current month), shaped for the line graph.
     */
    private function interestTrend(ReportDataService $service, Carbon $endDate): array
    {
        $lastDate = $endDate->isFuture() ? now() : $endDate;

        $months = $service->getMonthlyInterestIncome(
            auth()->user(), $lastDate->copy()->startOfMonth()->subMonths(11), $lastDate
        );

        $series = fn (string $field) => array_map(
            fn ($value) => round($value, 2), array_column($months, $field)
        );

        return [
            'labels'  => array_map(fn ($key) => Carbon::parse($key . '-01')->format('M y'), array_keys($months)),
            'gross'   => $series('total'),
            'net'     => $series('net'),
            'savings' => $series('savings_net'),
            'loans'   => $series('loan_net'),
        ];
    }

    /**
     * % change from $previous to $current. Uses abs($previous) so a net cash
     * flow moving from -20k to -10k reads as an improvement (+50%), not -50%.
     * Returns null when there is no previous figure to compare against.
     */
    private function percentChange(float $current, float $previous): ?float
    {
        if (abs($previous) < 0.005) {
            return null;
        }

        return round((($current - $previous) / abs($previous)) * 100, 1);
    }


    /**
     * Exclude transactions that represent client-fund pass-through money
     * (i.e. not the user's own income/spending) from a query — but keep
     * Client Commission transactions booked to an income category, since
     * those are real earned income, not passthrough.
     *
     * Mirrors the exclusion applied in BudgetController::index()'s
     * $actualsQuery and DashboardController::excludeClientFunds() so
     * report totals stay consistent with the budgets, dashboard, and
     * transactions summary views.
     *
     * Note: unlike Dashboard/Budget (which rely on whereHas/relations and
     * therefore need a correlated EXISTS against `categories`), every query
     * this method is applied to already joins `categories` directly, so we
     * can reference `categories.type` inline instead of a subquery.
     */
    private function excludeClientFunds(Builder $query): Builder
    {
        return $query->where(function ($q) {
            $q->where(function ($q2) {
                $q2->where('transactions.payment_method', '!=', 'Client Fund')
                    ->where('transactions.payment_method', '!=', 'Client Commission')
                    ->orWhereNull('transactions.payment_method');
            })
                ->orWhere(function ($q3) {
                    $q3->where('categories.type', 'income')
                        ->where('transactions.payment_method', 'Client Commission');
                });
        });
    }

    /**
     * Exclude categories that don't represent real spending or income
     * (loan mechanics, balance adjustments, client passthrough), plus the
     * extra names that only get stripped from *income* totals (Friend Loan
     * Given, Loan Recovery are loan mechanics, not earned income).
     *
     * Mirrors BudgetController::index()'s $actualsQuery / $incomeCategories
     * filters and DashboardController::excludeNonSpending() /
     * excludeNonIncome(). Since the queries here mix income and expense
     * rows together (grouped by category, split afterwards), both name
     * lists are excluded up front — the income-only names don't collide
     * with real expense category names.
     */
    private function excludeNonSpendingCategories(Builder $query): Builder
    {
        return $query->whereNotIn('categories.name', array_merge(
            self::NON_SPENDING_CATEGORY_NAMES,
            self::NON_INCOME_ONLY_CATEGORY_NAMES
        ));
    }
}
