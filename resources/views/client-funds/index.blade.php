@php $hideProfit = strcasecmp($clientFilter ?? '', 'Rose Seje') === 0; @endphp
<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <h2 class="font-semibold text-lg sm:text-xl text-gray-800 dark:text-gray-200 leading-tight">
                {{ __('Client Funds Management') }}
            </h2>
            <a href="{{ route('client-funds.create') }}"
               class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded text-sm text-center">
                + Record Client Fund
            </a>
        </div>
    </x-slot>

    <div class="py-3 sm:py-8 lg:py-12">
        <div class="max-w-7xl mx-auto px-3 sm:px-6 lg:px-8">

            {{-- Flash Messages --}}
            @if(session('success'))
                <div class="bg-green-100 text-green-700 p-3 rounded mb-4 text-sm">
                    {{ session('success') }}
                </div>
            @endif
            @if(session('error'))
                <div class="bg-red-100 text-red-700 p-3 rounded mb-4 text-sm">
                    {{ session('error') }}
                </div>
            @endif

            {{-- Unrecorded borrow shortfall diagnostics --}}
            @foreach($unrecordedShortfalls ?? [] as $accountId => $shortfall)
                @php $shortfallAccount = $allAccounts->firstWhere('id', $accountId); @endphp
                @if($shortfallAccount)
                    <div class="mb-4 bg-amber-50 dark:bg-amber-900/20 border-l-4 border-amber-400 p-3 sm:p-4">
                        <p class="text-sm text-amber-800 dark:text-amber-300">
                            ⚠️ <strong>{{ $shortfallAccount->name }}</strong> is short
                            {{ number_format($shortfall, 0) }} against what client fund
                            records say is still outstanding — likely borrowed but never
                            recorded. Open the relevant client below and use
                            <span class="font-medium">"Record Borrowed"</span> to log it.
                        </p>
                    </div>
                @endif
            @endforeach

            {{-- Summary Cards --}}
            <div class="grid grid-cols-2 {{ $hideProfit ? 'md:grid-cols-4' : 'md:grid-cols-5' }} gap-3 sm:gap-4 mb-6">
                <div class="bg-white dark:bg-gray-800 p-3 sm:p-4 rounded-lg shadow">
                    <p class="text-xs text-gray-600 dark:text-gray-400 mb-1">
                        {{ $clientFilter ? 'Received' : 'Total Received' }}
                    </p>
                    <p class="text-lg sm:text-xl font-bold text-blue-600">
                        {{ number_format($summary['total_received'], 0, '.', ',') }}
                    </p>
                </div>
                <div class="bg-white dark:bg-gray-800 p-3 sm:p-4 rounded-lg shadow">
                    <p class="text-xs text-gray-600 dark:text-gray-400 mb-1">
                        {{ $clientFilter ? 'Spent' : 'Total Spent' }}
                    </p>
                    <p class="text-lg sm:text-xl font-bold text-orange-600">
                        {{ number_format($summary['total_spent'], 0, '.', ',') }}
                    </p>
                </div>
                @unless($hideProfit)
                    <div class="bg-white dark:bg-gray-800 p-3 sm:p-4 rounded-lg shadow">
                        <p class="text-xs text-gray-600 dark:text-gray-400 mb-1">
                            {{ $clientFilter ? 'Your Profit' : 'Total Profit' }}
                        </p>
                        <p class="text-lg sm:text-xl font-bold text-green-600">
                            {{ number_format($summary['total_profit'], 0, '.', ',') }}
                        </p>
                    </div>
                @endunless
                <div class="bg-white dark:bg-gray-800 p-3 sm:p-4 rounded-lg shadow">
                    <p class="text-xs text-gray-600 dark:text-gray-400 mb-1">
                        {{ $clientFilter ? 'Pending Balance' : 'Total Pending' }}
                    </p>
                    <p class="text-lg sm:text-xl font-bold text-purple-600">
                        {{ number_format($summary['total_balance'], 0, '.', ',') }}
                    </p>
                </div>
                <div class="bg-white dark:bg-gray-800 p-3 sm:p-4 rounded-lg shadow">
                    <p class="text-xs text-gray-600 dark:text-gray-400 mb-1">
                        Borrowed (Unreturned)
                    </p>
                    <p class="text-lg sm:text-xl font-bold text-red-600">
                        {{ number_format($summary['total_borrowed'] ?? 0, 0, '.', ',') }}
                    </p>
                </div>
            </div>

            {{-- Per-Client Summary (only when not filtering) --}}
            @if(!$clientFilter)

                {{-- Toggle: show above the table --}}
                <div class="flex justify-end mb-2">
                    <a href="{{ request()->fullUrlWithQuery(['show_completed' => $showCompleted ? '0' : '1']) }}"
                       class="text-xs text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200 flex items-center gap-1 transition-colors">
                        @if($showCompleted)
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 4.411m0 0L21 21"/>
                            </svg>
                            Hide completed
                        @else
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
                            </svg>
                            Show completed
                        @endif
                    </a>
                </div>

                @if($clientTotals->count() > 0)
                    <div class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden mb-6">
                        <div class="p-3 sm:p-4 border-b border-gray-200 dark:border-gray-700 flex items-center justify-between">
                            <h3 class="text-base sm:text-lg font-semibold text-gray-800 dark:text-gray-200">
                                Per-Client Summary
                            </h3>
                            <span class="text-xs text-gray-500 dark:text-gray-400">
                                {{ $clientTotals->count() }} {{ Str::plural('client', $clientTotals->count()) }}
                                @if(!$showCompleted)
                                    <span class="ml-1 text-gray-400">(active only)</span>
                                @endif
                            </span>
                        </div>

                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead class="bg-gray-50 dark:bg-gray-700 text-gray-600 dark:text-gray-300">
                                <tr>
                                    <th class="px-4 py-3 text-left font-medium">Client</th>
                                    <th class="px-4 py-3 text-center font-medium hidden sm:table-cell">Entries</th>
                                    <th class="px-4 py-3 text-right font-medium">Received</th>
                                    <th class="px-4 py-3 text-right font-medium hidden md:table-cell">Spent</th>
                                    <th class="px-4 py-3 text-right font-medium hidden md:table-cell">Profit</th>
                                    <th class="px-4 py-3 text-right font-medium">Pending</th>
                                </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                @foreach($clientTotals as $client)
                                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-700/50 transition-colors">
                                        <td class="px-4 py-3">
                                            <a href="{{ route('client-funds.index', ['client' => $client->client_name]) }}"
                                               class="font-semibold text-indigo-600 hover:text-indigo-800 dark:text-indigo-400 dark:hover:text-indigo-200 hover:underline">
                                                {{ $client->client_name }}
                                            </a>
                                            <a href="{{ route('client-funds.client-expenses', $client->any_fund_id) }}"
                                               class="ml-2 text-xs text-gray-500 hover:text-indigo-600 dark:text-gray-400">
                                                📄 Expenses
                                            </a>
                                            {{-- Mobile: show spent/profit inline --}}
                                            <div class="md:hidden text-xs text-gray-500 mt-0.5">
                                                Spent: <span class="text-orange-600 font-medium">{{ number_format($client->total_spent, 0) }}</span>
                                                @if($client->total_profit > 0)
                                                    · Profit: <span class="text-green-600 font-medium">{{ number_format($client->total_profit, 0) }}</span>
                                                @endif
                                            </div>
                                        </td>
                                        <td class="px-4 py-3 text-center hidden sm:table-cell">
                                            <span class="inline-flex items-center justify-center w-6 h-6 rounded-full bg-indigo-100 dark:bg-indigo-900 text-indigo-700 dark:text-indigo-300 text-xs font-semibold">
                                                {{ $client->total_entries }}
                                            </span>
                                        </td>
                                        <td class="px-4 py-3 text-right font-semibold text-blue-600 dark:text-blue-400 whitespace-nowrap">
                                            {{ number_format($client->total_received, 0) }}
                                        </td>
                                        <td class="px-4 py-3 text-right text-orange-600 dark:text-orange-400 whitespace-nowrap hidden md:table-cell">
                                            {{ number_format($client->total_spent, 0) }}
                                        </td>
                                        <td class="px-4 py-3 text-right whitespace-nowrap hidden md:table-cell">
                                            @if($client->total_profit > 0)
                                                <span class="text-green-600 dark:text-green-400 font-medium">
                                                    {{ number_format($client->total_profit, 0) }}
                                                </span>
                                            @else
                                                <span class="text-gray-400">—</span>
                                            @endif
                                        </td>
                                        <td class="px-4 py-3 text-right whitespace-nowrap">
                                            @if($client->pending_balance > 0)
                                                <span class="font-bold text-purple-600 dark:text-purple-400">
                                                    {{ number_format($client->pending_balance, 0) }}
                                                </span>
                                            @else
                                                <span class="inline-flex items-center gap-1 text-green-600 dark:text-green-400 text-xs font-medium">
                                                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/>
                                                    </svg>
                                                    Settled
                                                </span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                                </tbody>

                                {{-- Totals Footer --}}
                                <tfoot class="bg-gray-50 dark:bg-gray-700 border-t-2 border-gray-200 dark:border-gray-600">
                                <tr>
                                    <td class="px-4 py-3 font-bold text-gray-900 dark:text-white">Total</td>
                                    <td class="px-4 py-3 hidden sm:table-cell"></td>
                                    <td class="px-4 py-3 text-right font-bold text-blue-600 dark:text-blue-400 whitespace-nowrap">
                                        {{ number_format($clientTotals->sum('total_received'), 0) }}
                                    </td>
                                    <td class="px-4 py-3 text-right font-bold text-orange-600 dark:text-orange-400 whitespace-nowrap hidden md:table-cell">
                                        {{ number_format($clientTotals->sum('total_spent'), 0) }}
                                    </td>
                                    <td class="px-4 py-3 text-right font-bold text-green-600 dark:text-green-400 whitespace-nowrap hidden md:table-cell">
                                        {{ number_format($clientTotals->sum('total_profit'), 0) }}
                                    </td>
                                    <td class="px-4 py-3 text-right font-bold text-purple-600 dark:text-purple-400 whitespace-nowrap">
                                        {{ number_format($clientTotals->sum('pending_balance'), 0) }}
                                    </td>
                                </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>

                @else
                    {{-- Empty state when no clients (or all hidden) --}}
                    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-8 text-center mb-6">
                        @if(!$showCompleted)
                            <svg class="w-16 h-16 mx-auto text-gray-400 dark:text-gray-600 mb-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/>
                            </svg>
                            <p class="text-gray-500 dark:text-gray-400 text-lg font-medium mb-2">All clients are settled!</p>
                            <p class="text-gray-400 dark:text-gray-500 text-sm mb-4">
                                <a href="{{ request()->fullUrlWithQuery(['show_completed' => '1']) }}"
                                   class="text-indigo-500 hover:underline">Show completed clients</a>
                                or record a new fund.
                            </p>
                        @else
                            <svg class="w-16 h-16 mx-auto text-gray-400 dark:text-gray-600 mb-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z"/>
                            </svg>
                            <p class="text-gray-500 dark:text-gray-400 text-lg font-medium mb-2">No client funds recorded yet</p>
                            <p class="text-gray-400 dark:text-gray-500 text-sm mb-4">Start by recording your first client fund</p>
                        @endif
                        <a href="{{ route('client-funds.create') }}"
                           class="inline-block bg-indigo-600 text-white px-6 py-2 rounded text-sm hover:bg-indigo-700 transition">
                            Record Client Fund
                        </a>
                    </div>
                @endif

            @endif

            {{-- Filtered Client Funds List (only when a client is selected) --}}
            @if($clientFilter)

                {{-- Filter Banner --}}
                <div class="mb-4 flex items-center justify-between bg-indigo-50 dark:bg-indigo-900/20 border border-indigo-200 dark:border-indigo-700 rounded-lg px-4 py-3">
                    <p class="text-sm text-indigo-700 dark:text-indigo-300">
                        Showing funds for <span class="font-bold">{{ $clientFilter }}</span>
                        <span class="ml-2 text-indigo-500">({{ $clientFunds->total() }} {{ Str::plural('entry', $clientFunds->total()) }})</span>
                    </p>
                    <div class="flex items-center gap-4">
                        @php $expensesFundId = $clientTotals->firstWhere('client_name', $clientFilter)->any_fund_id ?? null; @endphp
                        @if($expensesFundId)
                            <a href="{{ route('client-funds.client-expenses', $expensesFundId) }}"
                               class="text-xs text-indigo-600 hover:text-indigo-800 dark:text-indigo-400 font-medium">
                                📄 Expense history
                            </a>
                        @endif
                        {{-- Toggle for filtered view --}}
                        <a href="{{ request()->fullUrlWithQuery(['show_completed' => $showCompleted ? '0' : '1']) }}"
                           class="text-xs text-indigo-500 hover:text-indigo-700 dark:text-indigo-400 flex items-center gap-1 transition-colors">
                            @if($showCompleted)
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 4.411m0 0L21 21"/>
                                </svg>
                                Hide completed
                            @else
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
                                </svg>
                                Show completed
                            @endif
                        </a>

                        <a href="{{ route('client-funds.index') }}"
                           class="text-xs text-indigo-600 hover:text-indigo-800 dark:text-indigo-400 font-medium flex items-center gap-1">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                            </svg>
                            Back to all clients
                        </a>
                    </div>
                </div>

                {{-- Reconcile borrowed amount for this client --}}
                @php
                    $clientOutstanding = $clientTotals->firstWhere('client_name', $clientFilter)->pending_balance
                        ?? $clientFunds->sum('balance');
                @endphp
                @if(($clientOutstanding ?? 0) > 0
     && (($summary['client_unreturned_borrowed'] ?? 0) > 0 || ($unrecordedShortfalls ?? collect())->isNotEmpty()))
                    <div class="mb-4 bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-700 rounded-lg p-3 sm:p-4">
                        <h4 class="text-sm font-semibold text-red-800 dark:text-red-300 mb-1">
                            Record Borrowed Amount for {{ $clientFilter }}
                        </h4>
                        <p class="text-xs text-red-600 dark:text-red-400 mb-3">
                            If money that belongs to {{ $clientFilter }} was spent personally
                            (e.g. pooled savings account ran short), log it here. It's applied
                            oldest-fund-first against their outstanding balance
                            ({{ number_format($clientOutstanding, 0) }} available).
                        </p>
                        <form method="POST" action="{{ route('client-funds.reconcile-borrowed') }}"
                              class="grid grid-cols-1 sm:grid-cols-4 gap-2 sm:gap-3 items-end">
                            @csrf
                            <input type="hidden" name="client_name" value="{{ $clientFilter }}">
                            <div>
                                <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">Amount (KES)</label>
                                <input type="number" step="0.01" min="0.01" max="{{ $clientOutstanding }}" name="amount"
                                       class="w-full border rounded px-3 py-2 text-sm dark:bg-gray-700 dark:border-gray-600 dark:text-gray-200" required>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">Date</label>
                                <input type="date" name="date" value="{{ now()->format('Y-m-d') }}"
                                       class="w-full border rounded px-3 py-2 text-sm dark:bg-gray-700 dark:border-gray-600 dark:text-gray-200" required>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">Note (optional)</label>
                                <input type="text" name="description"
                                       class="w-full border rounded px-3 py-2 text-sm dark:bg-gray-700 dark:border-gray-600 dark:text-gray-200">
                            </div>
                            <div>
                                <button type="submit"
                                        class="w-full bg-red-600 hover:bg-red-700 text-white px-4 py-2 rounded text-sm font-medium transition">
                                    Record as Borrowed
                                </button>
                            </div>
                        </form>
                    </div>
                @endif

                {{-- Return (repay) borrowed amount for this client --}}
                @if(($summary['client_unreturned_borrowed'] ?? 0) > 0)
                    <div class="mb-4 bg-green-50 dark:bg-green-900/20 border border-green-200 dark:border-green-700 rounded-lg p-3 sm:p-4">
                        <h4 class="text-sm font-semibold text-green-800 dark:text-green-300 mb-1">
                            Return Borrowed Amount to {{ $clientFilter }}
                        </h4>
                        <p class="text-xs text-green-600 dark:text-green-400 mb-3">
                            Use this once you've actually deposited real money back — it will be applied
                            against {{ $clientFilter }}'s unreturned borrowed total
                            ({{ number_format($summary['client_unreturned_borrowed'], 0) }} outstanding),
                            oldest-borrowed-first.
                        </p>
                        <form method="POST" action="{{ route('client-funds.return-borrowed') }}"
                              class="grid grid-cols-1 sm:grid-cols-5 gap-2 sm:gap-3 items-end">
                            @csrf
                            <input type="hidden" name="client_name" value="{{ $clientFilter }}">
                            <div>
                                <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">Deposit Into</label>
                                <select name="account_id" class="w-full border rounded px-3 py-2 text-sm dark:bg-gray-700 dark:border-gray-600 dark:text-gray-200" required>
                                    <option value="">Select account</option>
                                    @foreach($allAccounts->whereIn('type', ['mpesa', 'bank', 'savings']) as $account)
                                        <option value="{{ $account->id }}">{{ $account->name }} ({{ ucfirst($account->type) }})</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">Amount (KES)</label>
                                <input type="number" step="0.01" min="0.01" max="{{ $summary['client_unreturned_borrowed'] }}" name="amount"
                                       class="w-full border rounded px-3 py-2 text-sm dark:bg-gray-700 dark:border-gray-600 dark:text-gray-200" required>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">Date</label>
                                <input type="date" name="date" value="{{ now()->format('Y-m-d') }}"
                                       class="w-full border rounded px-3 py-2 text-sm dark:bg-gray-700 dark:border-gray-600 dark:text-gray-200" required>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">Note (optional)</label>
                                <input type="text" name="description"
                                       class="w-full border rounded px-3 py-2 text-sm dark:bg-gray-700 dark:border-gray-600 dark:text-gray-200">
                            </div>
                            <div>
                                <button type="submit"
                                        class="w-full bg-green-600 hover:bg-green-700 text-white px-4 py-2 rounded text-sm font-medium transition">
                                    Record Return
                                </button>
                            </div>
                        </form>
                    </div>
                @endif

                {{-- Funds List --}}
                <div class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden">
                    <div class="p-3 sm:p-4 border-b border-gray-200 dark:border-gray-700">
                        <h3 class="text-base sm:text-lg font-semibold text-gray-800 dark:text-gray-200">
                            Funds — {{ $clientFilter }}
                        </h3>
                    </div>

                    @forelse($clientFunds as $fund)
                        <div class="p-3 sm:p-4 border-b border-gray-100 dark:border-gray-700 hover:bg-gray-50 dark:hover:bg-gray-700/50">
                            <div class="flex flex-col gap-3">

                                {{-- Top: Badges & Meta --}}
                                <div class="flex-1">
                                    <div class="flex flex-wrap items-center gap-2 mb-2">
                                        <span class="px-2 py-1 text-xs rounded-full whitespace-nowrap
                                            {{ $fund->status === 'completed' ? 'bg-green-100 text-green-700' : '' }}
                                            {{ $fund->status === 'pending'   ? 'bg-yellow-100 text-yellow-700' : '' }}
                                            {{ $fund->status === 'partial'   ? 'bg-blue-100 text-blue-700' : '' }}">
                                            {{ ucfirst($fund->status) }}
                                        </span>
                                        @unless($hideProfit)
                                            <span class="px-2 py-1 text-xs rounded-full whitespace-nowrap
                                                {{ $fund->type === 'commission' ? 'bg-purple-100 text-purple-700' : 'bg-gray-100 text-gray-700' }}">
                                                {{ $fund->type === 'commission' ? '💰 Profit' : '🔄 No Profit' }}
                                            </span>
                                        @endunless
                                        @php
                                            $fundBorrowed = $fund->transactions->where('is_borrowed', true)->sum('amount')
                                                - $fund->transactions->where('type', 'return')->sum('amount');
                                        @endphp
                                        @if($fundBorrowed > 0)
                                            <span class="px-2 py-1 text-xs rounded-full whitespace-nowrap bg-red-100 text-red-700">
                                                🚩 {{ number_format($fundBorrowed, 0) }} borrowed
                                            </span>
                                        @endif
                                    </div>
                                    <p class="text-sm font-medium text-gray-800 dark:text-gray-200 mb-1">{{ $fund->purpose }}</p>
                                    <p class="text-xs text-gray-500">
                                        {{ $fund->received_date->format('M d, Y') }} · {{ $fund->account->name }}
                                    </p>
                                </div>

                                {{-- Financial Summary --}}
                                <div class="grid grid-cols-2 sm:flex sm:flex-wrap gap-x-4 gap-y-2 text-xs sm:text-sm">
                                    <div>
                                        <span class="text-gray-600 dark:text-gray-400">Received:</span>
                                        <span class="font-semibold ml-1">{{ number_format($fund->amount_received, 0, '.', ',') }}</span>
                                    </div>
                                    <div>
                                        <span class="text-gray-600 dark:text-gray-400">Spent:</span>
                                        <span class="font-semibold text-orange-600 ml-1">{{ number_format($fund->amount_spent, 0, '.', ',') }}</span>
                                    </div>
                                    @if($fund->type === 'commission' && !$hideProfit)
                                        <div>
                                            <span class="text-gray-600 dark:text-gray-400">Profit:</span>
                                            <span class="font-semibold text-green-600 ml-1">{{ number_format($fund->profit_amount, 0, '.', ',') }}</span>
                                        </div>
                                    @endif
                                    <div>
                                        <span class="text-gray-600 dark:text-gray-400">Balance:</span>
                                        <span class="font-bold text-purple-600 ml-1">{{ number_format($fund->balance, 0, '.', ',') }}</span>
                                    </div>
                                </div>

                                {{-- Action --}}
                                <div>
                                    <a href="{{ route('client-funds.show', $fund) }}"
                                       class="inline-block bg-blue-500 hover:bg-blue-600 text-white px-4 py-2 rounded text-xs sm:text-sm text-center w-full sm:w-auto">
                                        View Details
                                    </a>
                                </div>
                            </div>
                        </div>
                    @empty
                        <div class="p-8 text-center">
                            @if(!$showCompleted)
                                <p class="text-gray-500 text-sm mb-3">
                                    No active funds for <span class="font-semibold">{{ $clientFilter }}</span>.
                                    <a href="{{ request()->fullUrlWithQuery(['show_completed' => '1']) }}"
                                       class="text-indigo-500 hover:underline ml-1">Show completed?</a>
                                </p>
                            @else
                                <p class="text-gray-500 text-sm mb-3">
                                    No funds found for <span class="font-semibold">{{ $clientFilter }}</span>.
                                </p>
                            @endif
                            <a href="{{ route('client-funds.index') }}"
                               class="inline-block bg-gray-100 dark:bg-gray-700 text-gray-700 dark:text-gray-300 px-4 py-2 rounded text-sm hover:bg-gray-200 transition">
                                Back to All Clients
                            </a>
                        </div>
                    @endforelse

                    {{-- Pagination --}}
                    @if($clientFunds->hasPages())
                        <div class="p-4 border-t border-gray-100 dark:border-gray-700">
                            {{ $clientFunds->links() }}
                        </div>
                    @endif
                </div>

            @endif

        </div>
    </div>

    <x-floating-action-button :quickAccount="$allAccounts->first()" />
</x-app-layout>
