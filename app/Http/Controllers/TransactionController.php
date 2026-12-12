<?php

namespace App\Http\Controllers;

use App\Filters\TransactionFilter;
use App\Http\Requests\StoreTransactionRequest;
use App\Http\Requests\UpdateTransactionRequest;
use App\Models\Account;
use App\Models\Category;
use App\Models\MobileMoneyTypeUsage;
use App\Models\SaccoLoan;
use App\Models\Transaction;
use App\Services\MobileMoneyRates;
use App\Services\ReportDataService;
use App\Services\TransactionService;
use App\Services\TransactionStatsService;
use Exception;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TransactionController extends Controller
{
    use AuthorizesRequests;

    /** 'Miscellaneous' is selectable on the form only between these dates (inclusive). */
    private const SEASONAL_CATEGORY = 'Miscellaneous';
    private const SEASONAL_FROM     = '2026-11-01';
    private const SEASONAL_UNTIL    = '2027-03-05';

    public function __construct(
        protected TransactionService      $transactionService,
        protected TransactionStatsService $stats,
    )
    {
    }

    public function index(Request $request)
    {
        $filter = $request->query('filter', 'today');
        $search = $request->query('search');
        $categoryId = $request->query('category_id');
        $accountId = $request->query('account_id');
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $showFees = $request->boolean('show_fees');

        $allowedSorts = ['date', 'description', 'amount', 'account', 'category'];
        $sortColumn = in_array($request->query('sort'), $allowedSorts) ? $request->query('sort') : 'date';
        $sortDirection = $request->query('direction') === 'asc' ? 'asc' : 'desc';

        $minYear = Transaction::selectRaw('YEAR(MIN(date)) as min_year')->value('min_year') ?? date('Y');
        $maxYear = date('Y');

        $query = Transaction::with(['category', 'account', 'feeTransaction']);

        if (!$showFees) {
            $query->where('is_transaction_fee', false);
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('transactions.description', 'like', '%' . $search . '%')
                    ->orWhereHas('category', fn($c) => $c->where('name', 'like', '%' . $search . '%'))
                    ->orWhereHas('account', fn($a) => $a->where('name', 'like', '%' . $search . '%'));
            });
        }

        if ($categoryId) {
            $query->where('category_id', $categoryId);
        }

        if ($accountId) {
            $query->where('account_id', $accountId);
        }

        TransactionFilter::applyDateFilter($query, $filter, $startDate, $endDate);

        // Aggregate total across the FULL filtered result set, before pagination
        // truncates it to one page — computed from a clone of the query at this
        // point, i.e. with every filter above applied but before the sort/join
        // logic below (which selects 'transactions.*' and joins accounts/categories
        // purely for ordering, not filtering) and before ->paginate() runs.
        //
        // Matches what each row's "Total:" annotation shows in the view
        // ($t->total_amount = amount + feeTransaction.amount): a plain sum('amount')
        // would silently exclude fees, since fee rows themselves are filtered out
        // of the result set whenever $showFees is false.
        $filteredTransactionIds = (clone $query)->pluck('transactions.id');

        $filteredTotal = Transaction::whereIn('id', $filteredTransactionIds)->sum('amount')
            + Transaction::where('is_transaction_fee', true)
                ->whereIn('fee_for_transaction_id', $filteredTransactionIds)
                ->sum('amount');

        match ($sortColumn) {
            'account' => $query->leftJoin('accounts', 'transactions.account_id', '=', 'accounts.id')
                ->orderBy('accounts.name', $sortDirection)
                ->select('transactions.*'),
            'category' => $query->leftJoin('categories', 'transactions.category_id', '=', 'categories.id')
                ->orderBy('categories.name', $sortDirection)
                ->select('transactions.*'),
            default => tap($query->orderBy($sortColumn, $sortDirection), function ($q) use ($sortColumn, $sortDirection) {
                if ($sortColumn === 'date') {
                    $q->orderBy('id', $sortDirection);
                }
            }),
        };

        $transactions = $query->paginate(25)->withQueryString();
        $categories = Category::where('user_id', Auth::id())->orderBy('type')->orderBy('name')->get();
        $accounts = $this->getActiveAccounts();

        return view('transactions.index', array_merge(
            compact(
                'transactions', 'filter', 'minYear', 'maxYear',
                'categories', 'accounts', 'search', 'categoryId', 'accountId',
                'startDate', 'endDate', 'showFees', 'sortColumn', 'sortDirection',
                'filteredTotal'
            ),
            $this->stats->totals(),
            $this->stats->feeTotals(),
            $this->feeCardTotals(),
            ['summary' => $this->stats->summary(), 'periodStats' => $this->stats->periodStats()],
        ));
    }

    public function create(Request $request)
    {
        $data = $this->formData();

        $data['selectedAccount'] = $request->account_id
            ? $data['accounts']->find($request->account_id)
            : null;

        return view('transactions.create', $data);
    }

    public function store(StoreTransactionRequest $request)
    {
        $this->authorize('create', Transaction::class);

        $validated = $request->validated();

        try {
            $account = Account::findOrFail($validated['account_id']);
            $oldBalance = $account->current_balance;

            $transaction = $this->transactionService->createTransaction($validated);

            $account->refresh(); // add this line

            Category::find($validated['category_id'])?->increment('usage_count');

            if (isset($validated['mobile_money_type']) && in_array($account->type, ['mpesa', 'airtel_money'])) {
                MobileMoneyTypeUsage::incrementUsage(Auth::id(), $account->type, $validated['mobile_money_type']);
            }

            $totalAmount = $transaction->amount + ($transaction->feeTransaction?->amount ?? 0);

            return redirect()->route('transactions.index')
                ->with('success', $this->buildSuccessMessage($transaction))
                ->with('show_balance_modal', true)
                ->with('account_name', $account->name)
                ->with('old_balance', number_format($oldBalance, 2))
                ->with('new_balance', number_format($account->current_balance, 2))
                ->with('transaction_amount', number_format($totalAmount, 2))
                ->with('transaction_type', $transaction->category->type);

        } catch (Exception $e) {
            return back()->with('error', $e->getMessage())->withInput();
        }
    }

    public function show(Transaction $transaction)
    {
        $this->authorize('view', $transaction);

        $transaction->load(['account', 'category', 'feeTransaction', 'mainTransaction']);

        return view('transactions.show', compact('transaction'));
    }

    public function edit(Transaction $transaction)
    {
        $this->authorize('update', $transaction);

        if (SaccoLoan::isDisbursement($transaction->id)) {
            return redirect()->route('sacco.index')
                ->with('error', 'This is a Sacco loan. Manage it from the Sacco page.');
        }

        if ($transaction->is_transaction_fee) {
            return redirect()->back()->with('error', 'System-generated transaction fees cannot be edited.');
        }

        // Get form data first. Pass the transaction's own account so it is always
        // selectable on the edit form, even when its balance has dropped below 1
        // (e.g. a 200 expense that took the account to 0).
        $formData = $this->formData($transaction->account_id, $transaction->category_id);

        // Override the default types with the transaction's actual type for editing
        // But also keep the original most-used types for other purposes
        $formData['defaultMpesaType'] = MobileMoneyTypeUsage::getMostUsedType(Auth::id(), 'mpesa') ?? 'send_money';
        $formData['defaultAirtelType'] = MobileMoneyTypeUsage::getMostUsedType(Auth::id(), 'airtel_money') ?? 'send_money';

        // Add the transaction's current mobile money type separately
        $formData['transactionMobileMoneyType'] = $transaction->mobile_money_type;

        // Add transaction to the array
        $formData['transaction'] = $transaction;

        return view('transactions.edit', $formData);
    }

    public function update(UpdateTransactionRequest $request, Transaction $transaction)
    {
        $this->authorize('update', $transaction);

        if (SaccoLoan::isDisbursement($transaction->id)) {
            return redirect()->route('sacco.index')
                ->with('error', 'This is a sacco loan. Manage it from the sacco page.');
        }

        try {
            $validated = $request->validated();
            $updatedTransaction = $this->transactionService->updateTransaction($transaction, $validated);

            if ($transaction->category_id != $validated['category_id']) {
                Category::find($validated['category_id'])?->increment('usage_count');
            }

            return redirect()->route('transactions.index', $updatedTransaction)
                ->with('success', 'Transaction updated successfully!');

        } catch (Exception $e) {
            return back()->with('error', $e->getMessage())->withInput();
        }
    }

    public function destroy(Transaction $transaction)
    {
        $this->authorize('delete', $transaction);

        if (SaccoLoan::isDisbursement($transaction->id)) {
            return redirect()->route('sacco.index')
                ->with('error', 'This is a sacco loan. Manage it from the sacco page.');
        }

        if ($transaction->is_transaction_fee) {
            return redirect()->back()->with('error', 'System-generated transaction fees cannot be deleted directly. Delete the main transaction instead.');
        }

        try {
            $this->transactionService->deleteTransaction($transaction);

            return redirect()->route('transactions.index')
                ->with('success', 'Transaction deleted successfully. Account balance has been updated.');

        } catch (Exception $e) {
            Log::error('Transaction deletion failed: ' . $e->getMessage());
            return back()->with('error', 'Failed to delete transaction: ' . $e->getMessage());
        }
    }


    public function restore($id)
    {
        $transaction = Transaction::onlyTrashed()->where('user_id', Auth::id())->findOrFail($id);

        DB::beginTransaction();

        try {
            $transaction->restore();
            Transaction::onlyTrashed()->find($transaction->related_fee_transaction_id)?->restore();
            $transaction->account->updateBalance();

            DB::commit();

            return redirect()->route('transactions.index')->with('success', 'Transaction restored successfully.');

        } catch (Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Failed to restore transaction: ' . $e->getMessage());
        }
    }

    public function forceDestroy($id)
    {
        $transaction = Transaction::onlyTrashed()->where('user_id', Auth::id())->findOrFail($id);

        $this->authorize('forceDelete', $transaction);

        DB::beginTransaction();

        try {
            Transaction::onlyTrashed()->find($transaction->related_fee_transaction_id)?->forceDelete();
            $transaction->forceDelete();
            // $transaction->account?->updateBalance();

            DB::commit();

            return redirect()->route('transactions.trash')->with('success', 'Transaction permanently deleted.');

        } catch (Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Failed to permanently delete transaction: ' . $e->getMessage());
        }
    }

    private function formData(?int $includeAccountId = null, ?int $includeCategoryId = null): array
    {
        $accounts = $this->getActiveAccounts($includeAccountId);

        return array_merge(
            $this->getCategoriesForForm($includeCategoryId),
            [
                'accounts' => $accounts,
                'mpesaCosts' => MobileMoneyRates::costs('mpesa'),
                'airtelCosts' => MobileMoneyRates::costs('airtel_money'),
                'mpesaTransactionTypes' => $this->getTransactionTypes('mpesa'),
                'airtelTransactionTypes' => $this->getTransactionTypes('airtel_money'),
                'defaultMpesaType' => MobileMoneyTypeUsage::getMostUsedType(Auth::id(), 'mpesa') ?? 'send_money',
                'defaultAirtelType' => MobileMoneyTypeUsage::getMostUsedType(Auth::id(), 'airtel_money') ?? 'send_money',
                'mpesaAccount' => $accounts->where('type', 'mpesa')->first(),
            ]
        );
    }

    private function buildSuccessMessage(Transaction $transaction): string
    {
        $message = 'Transaction recorded successfully';

        if ($transaction->feeTransaction) {
            $feeAmount = number_format($transaction->feeTransaction->amount, 2);
            $message .= " (including KSh {$feeAmount} transaction fee)";
        }

        return $message;
    }

    private function getCategoriesForForm(?int $includeCategoryId = null): array
    {
        $excludedCategories = array_merge(
            ReportDataService::nonSpendingCategoryNames(),
            // Picker-only exclusions: parent groupers and fee/refund
            // categories that are never real income/expense but also
            // aren't part of the reporting exclusion list (they're not
            // reachable via normal transaction entry to begin with,
            // or are meta-categories like 'Income'/'Loans' used only
            // as parent groupers in the category tree).
            ['Income', 'Loans', 'Excise Duty', 'Loan Fees Refund', 'Facility Fee Refund', 'Transaction Fees', TransactionService::LOAN_FEES_CATEGORY],
        );

        $allowedChildren = ['Loan Repayment']; // exceptions that bypass parent exclusion

        $allCategories = Category::where('user_id', Auth::id())
            ->whereNotNull('parent_id')
            ->where('is_active', true)
            ->whereNotIn('name', $excludedCategories)
            ->with('parent')
            ->orderBy('usage_count', 'desc')
            ->orderBy('name')
            ->get()
            ->filter(fn($c) => $c->parent && (
                    !in_array($c->parent->name, $excludedCategories)
                    || in_array($c->name, $allowedChildren)
                ));

        $parentCategories = Category::where('user_id', Auth::id())
            ->whereNull('parent_id')
            ->where('is_active', true)
            ->whereNotIn('name', $excludedCategories)
            ->get()
            ->keyBy('id');

        $injectedParents = collect();
        foreach ($allCategories as $child) {
            if ($child->parent && in_array($child->parent->name, $excludedCategories)) {
                $injectedParents->put($child->parent_id, $child->parent);
            }
        }

        $allParents = $parentCategories->union($injectedParents);

        $categoryGroups = $allParents->map(fn($parent) => [
            'id'       => $parent->id,
            'name'     => $parent->name,
            'icon'     => $parent->icon,
            'type'     => $parent->type,
            'children' => $allCategories->where('parent_id', $parent->id)->values(),
        ])->filter(fn($g) => $g['children']->isNotEmpty())->values();

        $allCategoriesArray = $this->withSeasonalCategory($allCategories, $includeCategoryId)->map(fn($c) => [
            'id'          => $c->id,
            'name'        => $c->name,
            'icon'        => $c->icon,
            'parent_id'   => $c->parent_id,
            'usage_count' => $c->usage_count,
        ])->values()->toArray();

        return compact('categoryGroups', 'allCategoriesArray');
    }

    /**
     * Adds 'Miscellaneous' to the dropdown during its date window. It is a
     * parent category, so the normal subcategory query never returns it.
     * A transaction already using it keeps it when edited outside the window.
     */
    private function withSeasonalCategory($categories, ?int $includeCategoryId)
    {
        $seasonal = Category::where('user_id', Auth::id())
            ->where('name', self::SEASONAL_CATEGORY)
            ->first();

        if (! $seasonal || $categories->contains('id', $seasonal->id)) {
            return $categories;
        }

        $today    = now('Africa/Nairobi')->toDateString();
        $inWindow = $today >= self::SEASONAL_FROM && $today <= self::SEASONAL_UNTIL;

        if (! $inWindow && $includeCategoryId !== $seasonal->id) {
            return $categories;
        }

        // toBase() keeps the original collection untouched.
        return $categories->toBase()->concat([$seasonal]);
    }

    /**
     * Accounts selectable on the forms. Accounts with a balance below 1 are
     * normally hidden (nothing to spend), but when editing an existing
     * transaction its own account must stay available, otherwise a transaction
     * that emptied the account could never be edited.
     */
    private function getActiveAccounts(?int $includeAccountId = null)
    {
        return Account::where('user_id', Auth::id())
            ->where('is_active', true)
            ->where('type', '!=', 'savings')
            ->where(function ($q) use ($includeAccountId) {
                $q->where('current_balance', '>=', 1);

                if ($includeAccountId) {
                    $q->orWhere('id', $includeAccountId);
                }
            })
            ->orderBy('name')
            ->get();
    }

    private function getTransactionTypes(string $accountType): array
    {
        $baseTypes = MobileMoneyRates::types($accountType);

        return array_map(
            fn($key, $label) => ['key' => $key, 'label' => $label],
            array_keys($baseTypes),
            $baseTypes,
        );
    }
    private function feeCardTotals(): array
    {
        $loanCategoryIds = Category::where('user_id', Auth::id())
            ->where('name', TransactionService::LOAN_FEES_CATEGORY)
            ->pluck('id');

        $sum = fn (bool $loan, $from = null, $to = null) => Transaction::where('is_transaction_fee', true)
            ->when(
                $loan,
                fn ($q) => $q->whereIn('category_id', $loanCategoryIds),
                fn ($q) => $q->whereNotIn('category_id', $loanCategoryIds)
            )
            ->when($from, fn ($q) => $q->whereBetween('date', [$from, $to]))
            ->sum('amount');

        $thisStart = now()->startOfMonth();
        $thisEnd   = now()->endOfMonth();
        $lastStart = now()->subMonthNoOverflow()->startOfMonth();
        $lastEnd   = now()->subMonthNoOverflow()->endOfMonth();

        return [
            'totalFeesThisMonth' => $sum(false, $thisStart, $thisEnd),
            'totalFeesLastMonth' => $sum(false, $lastStart, $lastEnd),
            'totalFeesAll'       => $sum(false),
            'loanFeesThisMonth'  => $sum(true, $thisStart, $thisEnd),
            'loanFeesLastMonth'  => $sum(true, $lastStart, $lastEnd),
            'loanFeesAll'        => $sum(true),
        ];
    }
}
