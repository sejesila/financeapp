<x-app-layout>
    @php
        // Display-only short names. Keys must match the category name exactly.
        $shortNames = [
            'Salary'                 => 'Main',
            'Side Income'            => 'S.H',
            'Loan Interest'          => 'L.I',
            'Interest'               => 'E.I',
            'School Fees & Supplies' => 'Fees',
            'Referrer Commission'    => 'Commission',
            'Loan Transaction Fees'  => 'Loan Txn fees',
            'Bike Commute'           => 'Bike',
        ];
        $displayName = fn ($name) => $shortNames[$name] ?? $name;
    @endphp

    {{-- Header --}}
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h2 class="text-lg sm:text-xl font-semibold text-gray-800 dark:text-gray-200">
                    Budget Overview
                </h2>
                <p class="text-xs sm:text-sm text-gray-500">
                    {{ $year }} annual budget performance
                </p>
            </div>

            <div class="flex items-center gap-3">
                {{-- Year Selector --}}
                <div class="relative" x-data="{ open: false, selectedYear: {{ $year }} }">
                    <button
                        @click="open = !open"
                        @click.outside="open = false"
                        class="flex items-center gap-2 rounded-md border border-gray-300 dark:border-gray-700 bg-white dark:bg-gray-900 px-3 sm:px-4 py-2 text-sm text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-800 transition"
                    >
                        <span class="font-medium">{{ $year }}</span>
                        <svg class="w-4 h-4 transition-transform" :class="{ 'rotate-180': open }" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                        </svg>
                    </button>

                    <div
                        x-show="open"
                        x-transition
                        class="absolute right-0 mt-2 w-48 bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-lg shadow-lg z-50 overflow-hidden"
                        style="display: none;"
                    >
                        {{-- Recent Years --}}
                        <div class="border-b border-gray-200 dark:border-gray-700">
                            @php
                                $currentYear = date('Y');
                                $recentYears = range($currentYear, max($minYear, $currentYear - 3));
                            @endphp
                            @foreach($recentYears as $y)
                                <a
                                    href="{{ url('budgets/' . $y) }}"
                                    class="block px-4 py-2 text-sm hover:bg-gray-50 dark:hover:bg-gray-700 transition {{ $y == $year ? 'bg-indigo-50 dark:bg-indigo-900/30 text-indigo-600 dark:text-indigo-400 font-semibold' : 'text-gray-700 dark:text-gray-300' }}"
                                >
                                    {{ $y }}
                                    @if($y == $currentYear)
                                        <span class="text-xs text-gray-500 dark:text-gray-400">(Current)</span>
                                    @endif
                                </a>
                            @endforeach
                        </div>

                        {{-- All Years Option --}}
                        @if($maxYear - $minYear > 3)
                            <button
                                @click="$dispatch('open-all-years-modal')"
                                class="w-full px-4 py-2 text-left text-sm text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700 transition flex items-center justify-between"
                            >
                                <span>All Years</span>
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path>
                                </svg>
                            </button>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </x-slot>

    <div
        x-data="budgetPage()"
        class="mx-auto max-w-7xl py-4 sm:py-10 space-y-6 sm:space-y-10 px-4 sm:px-6 lg:px-8"
    >

        {{-- Flash --}}
        @if(session('success'))
            <div class="rounded-md bg-green-100 px-4 py-3 text-sm text-green-700">
                {{ session('success') }}
            </div>
        @endif

        {{-- Mobile: Card-based view --}}
        <div class="lg:hidden space-y-6" x-data="{ selectedMonth: {{ $currentMonth }} }">
            <div class="flex items-center justify-between">
                <div>
                    <h3 class="text-lg font-semibold text-gray-800 dark:text-gray-200">
                        Monthly Budget Details
                    </h3>
                    <p class="text-xs text-gray-500">
                        Auto-generated from transactions
                    </p>
                </div>
                {{-- Budget comparison toggle (mobile) --}}
                <button
                    @click="showBudget = !showBudget"
                    :class="showBudget ? 'bg-indigo-600 text-white' : 'bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-300 border border-gray-300 dark:border-gray-600'"
                    class="flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-medium transition"
                >
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"></path>
                    </svg>
                    vs Budget
                </button>
            </div>

            {{-- Month Selector for Mobile --}}
            <div class="flex overflow-x-auto gap-2 pb-2 -mx-4 px-4 scrollbar-hide">
                @for($m = 1; $m <= 12; $m++)
                    <button
                        @click="selectedMonth = {{ $m }}"
                        :class="selectedMonth === {{ $m }} ? 'bg-indigo-600 text-white' : 'bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-300'"
                        class="flex-shrink-0 px-4 py-2 rounded-lg border border-gray-200 dark:border-gray-700 text-sm font-medium transition"
                    >
                        {{ \Carbon\Carbon::create()->month($m)->format('M') }}
                    </button>
                @endfor
            </div>

            {{-- Monthly Breakdown Cards --}}
            <div>
                @for($m = 1; $m <= 12; $m++)
                    <div x-show="selectedMonth === {{ $m }}" class="space-y-4">
                        {{-- Income Section --}}
                        <div class="bg-white dark:bg-gray-800 rounded-lg shadow-sm p-4">
                            <div class="flex items-center justify-between mb-3">
                                <h4 class="font-semibold text-green-600 dark:text-green-400 flex items-center gap-2">
                                    <span class="text-lg">💰</span>
                                    INCOME
                                </h4>
                                @php
                                    $monthIncome = 0;
                                    foreach($incomeCategories as $cat) {
                                        $monthIncome += $actuals[$cat->id][$m] ?? 0;
                                    }
                                @endphp
                                <span class="text-lg font-bold text-green-600 dark:text-green-400">
                                    {{ number_format($monthIncome, 0) }}
                                </span>
                            </div>
                            <div class="space-y-3">
                                @foreach($incomeCategories as $category)
                                    @php
                                        $actualAmount = $actuals[$category->id][$m] ?? 0;
                                        $budgetKey = $category->id . '-' . $m;
                                        $budgetAmount = $budgets->get($budgetKey)->amount ?? 0;
                                        $variance = $actualAmount - $budgetAmount;
                                        $monthSharePercent = $monthIncome > 0 ? round(($actualAmount / $monthIncome) * 100, 1) : 0;
                                        $hasNet = round($netInterest[$category->name][$m] ?? 0) != 0;
                                    @endphp
                                    @if($actualAmount > 0 || $budgetAmount > 0 || $hasNet)
                                        <div class="text-sm">
                                            <div class="flex items-center justify-between">
                                                <span class="text-gray-700 dark:text-gray-300" title="{{ $category->name }}">{{ $displayName($category->name) }}</span>
                                                <div class="flex items-center gap-2">
                                                    @if($actualAmount > 0)
                                                        <span class="text-xs text-gray-400 dark:text-gray-500">{{ $monthSharePercent }}%</span>
                                                    @endif
                                                    <span class="font-medium text-green-600 dark:text-green-400">
                                                        {{ number_format($actualAmount, 0) }}
                                                    </span>
                                                </div>
                                            </div>
                                            @php $net = $netInterest[$category->name][$m] ?? null; @endphp
                                            @if($net !== null && ($actualAmount > 0 || $hasNet))
                                                <div class="mt-1 flex items-center justify-between text-xs text-gray-500 dark:text-gray-400">
                                                    <span>Net after costs</span>
                                                    <span class="font-medium {{ round($net) < 0 ? 'text-red-500' : '' }}">{{ number_format($net, 0) }}</span>
                                                </div>
                                            @endif
                                            <div x-show="showBudget" class="mt-1 flex items-center justify-between text-xs text-gray-500 dark:text-gray-400">
                                                <span>Budget</span>
                                                <div class="flex items-center gap-2">
                                                    <span>{{ number_format($budgetAmount, 0) }}</span>
                                                    @if($budgetAmount > 0)
                                                        <span class="{{ $variance >= 0 ? 'text-green-600' : 'text-red-500' }} font-medium">
                                                            {{ $variance >= 0 ? '+' : '' }}{{ number_format($variance, 0) }}
                                                        </span>
                                                    @endif
                                                </div>
                                            </div>
                                        </div>
                                    @endif
                                @endforeach
                            </div>
                        </div>

                        {{-- Expenses Section --}}
                        <div class="bg-white dark:bg-gray-800 rounded-lg shadow-sm p-4">
                            <div class="flex items-center justify-between mb-3">
                                <h4 class="font-semibold text-red-600 dark:text-red-400 flex items-center gap-2">
                                    <span class="text-lg">💸</span>
                                    EXPENSES
                                </h4>
                                @php
                                    $monthExpense = 0;
                                    foreach($expenseCategories as $cat) {
                                        $monthExpense += $actuals[$cat->id][$m] ?? 0;
                                    }
                                @endphp
                                <span class="text-lg font-bold text-red-600 dark:text-red-400">
                                    {{ number_format($monthExpense, 0) }}
                                </span>
                            </div>
                            <div class="space-y-3">
                                @foreach($expenseCategories as $category)
                                    @php
                                        $actualAmount = $actuals[$category->id][$m] ?? 0;
                                        $budgetKey = $category->id . '-' . $m;
                                        $budgetAmount = $budgets->get($budgetKey)->amount ?? 0;
                                        $variance = $actualAmount - $budgetAmount;
                                        $monthSharePercent = $monthExpense > 0 ? round(($actualAmount / $monthExpense) * 100, 1) : 0;
                                    @endphp
                                    @if($actualAmount > 0 || $budgetAmount > 0)
                                        <div class="text-sm">
                                            <div class="flex items-center justify-between">
                                                <span class="text-gray-700 dark:text-gray-300 flex items-center gap-1.5" title="{{ $category->name }}">
                                                    <span class="inline-block w-2 h-2 rounded-full {{ ($category->rule_group ?? 'needs') === 'wants' ? 'bg-amber-500' : 'bg-blue-500' }}"></span>
                                                    {{ $displayName($category->name) }}
                                                </span>
                                                <div class="flex items-center gap-2">
                                                    @if($actualAmount > 0)
                                                        <span class="text-xs text-gray-400 dark:text-gray-500">{{ $monthSharePercent }}%</span>
                                                    @endif
                                                    <span class="font-medium text-red-600 dark:text-red-400">
                                                        {{ number_format($actualAmount, 0) }}
                                                    </span>
                                                </div>
                                            </div>
                                            <div x-show="showBudget" class="mt-1 flex items-center justify-between text-xs text-gray-500 dark:text-gray-400">
                                                <span>Budget</span>
                                                <div class="flex items-center gap-2">
                                                    <span>{{ number_format($budgetAmount, 0) }}</span>
                                                    @if($budgetAmount > 0)
                                                        {{-- For expenses: positive variance = over budget = bad = red --}}
                                                        <span class="{{ $variance <= 0 ? 'text-green-600' : 'text-red-500' }} font-medium">
                                                            {{ $variance >= 0 ? '+' : '' }}{{ number_format($variance, 0) }}
                                                        </span>
                                                    @endif
                                                </div>
                                            </div>
                                        </div>
                                    @endif
                                @endforeach
                            </div>
                        </div>

                        {{-- Net Income Card --}}
                        <div class="bg-gradient-to-r from-blue-50 to-indigo-50 dark:from-blue-900/20 dark:to-indigo-900/20 rounded-lg shadow-sm p-4 border-2 border-blue-200 dark:border-blue-800">
                            <div class="flex items-center justify-between">
                                <h4 class="font-semibold text-blue-800 dark:text-blue-200">
                                    NET INCOME
                                </h4>
                                @php
                                    $netAmount = $monthIncome - $monthExpense;
                                @endphp
                                <span class="text-xl font-bold {{ $netAmount < 0 ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400' }}">
                                    {{ number_format($netAmount, 0) }}
                                </span>
                            </div>
                        </div>
                        {{-- Referrer share owed (Mobile) --}}
                        @if(($referrerOwedByMonth[$m] ?? 0) > 0)
                            <div class="bg-amber-50 dark:bg-amber-900/20 rounded-lg shadow-sm p-3 border border-amber-200 dark:border-amber-800">
                                <div class="flex items-center justify-between">
                                    <span class="text-xs font-semibold text-amber-800 dark:text-amber-200">Referrer share owed</span>
                                    <span class="font-bold text-amber-700 dark:text-amber-300">
                                        −{{ number_format($referrerOwedByMonth[$m], 0) }}
                                    </span>
                                </div>
                                @php $netAfterShare = $netAmount - $referrerOwedByMonth[$m]; @endphp
                                <div class="flex items-center justify-between mt-2 pt-2 border-t border-amber-200 dark:border-amber-800">
                                    <span class="text-xs font-semibold text-gray-800 dark:text-gray-200">Net after referrer share</span>
                                    <span class="font-bold {{ $netAfterShare < 0 ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400' }}">
                                        {{ number_format($netAfterShare, 0) }}
                                    </span>
                                </div>
                            </div>
                        @endif

                        {{-- Savings Withdrawal Context (Mobile) --}}
                        @php
                            $savingsUsed = $savingsWithdrawals[$m]->total ?? 0;
                        @endphp
                        @if($savingsUsed > 0)
                            <div class="bg-purple-50 dark:bg-purple-900/20 rounded-lg shadow-sm p-3 border border-purple-200 dark:border-purple-800">
                                <div class="flex items-center gap-2 mb-1">
                                    <svg class="w-4 h-4 text-purple-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                    </svg>
                                    <span class="text-xs font-semibold text-purple-800 dark:text-purple-200">
                                        Savings Used
                                    </span>
                                </div>
                                <div class="flex items-center justify-between">
                                    <span class="text-xs text-purple-700 dark:text-purple-300">
                                        Withdrawn from savings
                                    </span>
                                    <span class="font-bold text-purple-600 dark:text-purple-400">
                                        {{ number_format($savingsUsed, 0) }}
                                    </span>
                                </div>
                            </div>
                        @endif

                        {{-- 50/30/20 Rule (Mobile) --}}
                        @php $ruleM = $budgetRule[$m]; @endphp
                        <div class="bg-white dark:bg-gray-800 rounded-lg shadow-sm p-4 space-y-3">
                            <h4 class="font-semibold text-gray-800 dark:text-gray-200 flex items-center gap-2">
                                <span class="text-lg">📐</span>
                                50/30/20 Rule
                            </h4>
                            @foreach([
                                ['label' => 'Needs', 'target' => 50, 'actual' => $ruleM->needs_pct, 'amount' => $ruleM->needs, 'color' => 'blue', 'bad_if' => 'over'],
                                ['label' => 'Wants', 'target' => 30, 'actual' => $ruleM->wants_pct, 'amount' => $ruleM->wants, 'color' => 'amber', 'bad_if' => 'over'],
                                ['label' => 'Savings', 'target' => 20, 'actual' => $ruleM->savings_pct, 'amount' => $ruleM->savings, 'color' => 'green', 'bad_if' => 'under'],
                            ] as $row)
                                @php
                                    $isBad = $row['bad_if'] === 'over' ? $row['actual'] > $row['target'] : $row['actual'] < $row['target'];
                                @endphp
                                <div>
                                    <div class="flex items-center justify-between text-xs mb-1">
                                        <span class="text-gray-600 dark:text-gray-400">{{ $row['label'] }} <span class="text-gray-400">({{ $row['target'] }}% target)</span></span>
                                        <span class="font-medium {{ $isBad ? 'text-red-500' : 'text-gray-700 dark:text-gray-300' }}">
                                            {{ number_format($row['amount'], 0) }} ({{ $row['actual'] }}%)
                                        </span>
                                    </div>
                                    <div class="w-full bg-gray-100 dark:bg-gray-700 rounded-full h-1.5">
                                        <div class="bg-{{ $row['color'] }}-500 h-1.5 rounded-full" style="width: {{ min(100, $row['actual']) }}%"></div>
                                    </div>
                                </div>
                            @endforeach
                            @if($ruleM->income == 0)
                                <p class="text-xs text-amber-600">No income recorded for {{ \Carbon\Carbon::create()->month($m)->format('F') }} yet.</p>
                            @endif
                        </div>
                    </div>
                @endfor
            </div>

            {{-- Yearly Summary for Mobile --}}
            <div class="bg-white dark:bg-gray-800 rounded-lg shadow-sm p-4 space-y-3">
                <h4 class="font-semibold text-gray-800 dark:text-gray-200 mb-3">{{ $year }} Summary</h4>

                <div class="flex items-center justify-between pb-2 border-b border-gray-200 dark:border-gray-700">
                    <span class="text-sm text-gray-600 dark:text-gray-400">Total Income</span>
                    <span class="font-bold text-green-600 dark:text-green-400">
                        {{ number_format($incomeCategories->sum('yearly_total'), 0) }}
                    </span>
                </div>

                <div class="flex items-center justify-between pb-2 border-b border-gray-200 dark:border-gray-700">
                    <span class="text-sm text-gray-600 dark:text-gray-400">Total Expenses</span>
                    <span class="font-bold text-red-600 dark:text-red-400">
                        {{ number_format($expenseCategories->sum('yearly_total'), 0) }}
                    </span>
                </div>

                @if($savingsWithdrawals->sum('total') > 0)
                    <div class="flex items-center justify-between pb-2 border-b border-gray-200 dark:border-gray-700">
                        <span class="text-sm text-purple-600 dark:text-purple-400">Savings Used</span>
                        <span class="font-bold text-purple-600 dark:text-purple-400">
                            {{ number_format($savingsWithdrawals->sum('total'), 0) }}
                        </span>
                    </div>
                @endif
                @if(array_sum($referrerOwedByMonth) > 0)
                    <div class="flex items-center justify-between pb-2 border-b border-gray-200 dark:border-gray-700">
                        <span class="text-sm text-amber-600 dark:text-amber-400">Referrer share owed</span>
                        <span class="font-bold text-amber-600 dark:text-amber-400">
                            −{{ number_format(array_sum($referrerOwedByMonth), 0) }}
                        </span>
                    </div>
                @endif

                <div class="flex items-center justify-between pt-2">
                    <span class="font-semibold text-gray-800 dark:text-gray-200">Net Income</span>
                    @php
                        $yearlyNet = $incomeCategories->sum('yearly_total') - $expenseCategories->sum('yearly_total');
                    @endphp
                    <span class="text-lg font-bold {{ $yearlyNet < 0 ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400' }}">
                        {{ number_format($yearlyNet, 0) }}
                    </span>
                </div>

                @if(array_sum($referrerOwedByMonth) > 0)
                    @php $yearlyNetAfterShare = $yearlyNet - array_sum($referrerOwedByMonth); @endphp
                    <div class="flex items-center justify-between pt-2 border-t border-gray-200 dark:border-gray-700">
                        <span class="text-sm text-gray-600 dark:text-gray-400">Net after referrer share</span>
                        <span class="font-bold {{ $yearlyNetAfterShare < 0 ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400' }}">
                            {{ number_format($yearlyNetAfterShare, 0) }}
                        </span>
                    </div>
                @endif
            </div>
        </div>

        {{-- Desktop: Table view --}}
        <div class="hidden lg:block space-y-4">
            <div class="flex justify-between items-center">
                <div>
                    <h3 class="text-lg font-semibold text-gray-800 dark:text-gray-200">
                        Monthly Budget Details
                    </h3>
                    <p class="text-xs text-gray-500 mt-1">
                        Budgets are automatically generated from your transactions
                    </p>
                    <p class="text-xs text-gray-500">
                        "Net" under interest is after costs and referrer share. Totals use gross figures.
                    </p>
                </div>

                {{-- Budget comparison toggle (desktop) --}}
                <div class="flex items-center gap-3">
                    <span class="text-sm text-gray-500 dark:text-gray-400">Show budget comparison</span>
                    <button
                        @click="showBudget = !showBudget"
                        :class="showBudget ? 'bg-indigo-600' : 'bg-gray-200 dark:bg-gray-700'"
                        class="relative inline-flex h-6 w-11 flex-shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                        role="switch"
                        :aria-checked="showBudget"
                    >
                        <span
                            :class="showBudget ? 'translate-x-5' : 'translate-x-0'"
                            class="pointer-events-none inline-block h-5 w-5 transform rounded-full bg-white shadow ring-0 transition duration-200 ease-in-out"
                        ></span>
                    </button>
                </div>
            </div>

            {{-- Legend (shown when budget mode on) --}}
            <div x-show="showBudget" x-transition class="flex items-center gap-5 text-xs text-gray-500 dark:text-gray-400 bg-gray-50 dark:bg-gray-800/50 rounded-lg px-4 py-2">
                <span class="font-semibold text-gray-600 dark:text-gray-300">Each cell:</span>
                <span class="flex items-center gap-1.5">
                    <span class="inline-block w-3 h-3 rounded-sm bg-gray-100 dark:bg-gray-700 border border-gray-300 dark:border-gray-600"></span>
                    Actual
                </span>
                <span class="flex items-center gap-1.5">
                    <span class="inline-block w-3 h-3 rounded-sm bg-indigo-50 dark:bg-indigo-900/30 border border-indigo-200 dark:border-indigo-700"></span>
                    Budget (click to edit)
                </span>
                <span class="flex items-center gap-1.5">
                    <span class="inline-block w-2 h-2 rounded-full bg-green-500"></span>
                    Under budget
                </span>
                <span class="flex items-center gap-1.5">
                    <span class="inline-block w-2 h-2 rounded-full bg-red-500"></span>
                    Over budget
                </span>
            </div>

            {{-- 50/30/20 category legend (always visible, not tied to the budget-comparison toggle) --}}
            <div class="flex items-center gap-5 text-xs text-gray-500 dark:text-gray-400 bg-gray-50 dark:bg-gray-800/50 rounded-lg px-4 py-2">
                <span class="font-semibold text-gray-600 dark:text-gray-300">50/30/20:</span>
                <span class="flex items-center gap-1.5">
                    <span class="inline-block w-2.5 h-2.5 rounded-full bg-blue-500"></span>
                    Needs
                </span>
                <span class="flex items-center gap-1.5">
                    <span class="inline-block w-2.5 h-2.5 rounded-full bg-amber-500"></span>
                    Wants
                </span>
                <span class="flex items-center gap-1.5">
                    <span class="inline-block w-2.5 h-2.5 rounded-full bg-purple-500"></span>
                    Savings (tracked separately, see row below)
                </span>
            </div>

            <div class="overflow-x-auto rounded-lg border bg-white dark:bg-gray-800 shadow-sm">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-100 dark:bg-gray-700">
                    <tr>
                        <th class="px-3 py-2 text-left w-44 font-semibold text-gray-700 dark:text-gray-300">Category</th>
                        @for($m = 1; $m <= 12; $m++)
                            <th class="px-2 py-2 text-center font-semibold text-gray-700 dark:text-gray-300 {{ ($year == date('Y') && $m == $currentMonth) ? 'bg-blue-100 dark:bg-blue-900/30' : '' }}">
                                {{ \Carbon\Carbon::create()->month($m)->format('M') }}
                            </th>
                        @endfor
                        <th class="px-3 py-2 text-center bg-indigo-100 dark:bg-indigo-900 font-semibold text-gray-700 dark:text-gray-300">
                            Total
                        </th>
                    </tr>
                    </thead>

                    <tbody>
                    {{-- INCOME --}}
                    <tr class="bg-green-100 dark:bg-green-900">
                        <td colspan="14" class="p-2 font-bold text-gray-800 dark:text-gray-200">INCOME</td>
                    </tr>

                    @foreach($incomeCategoriesDisplay as $category)
                        <tr class="border-b hover:bg-gray-50 dark:hover:bg-gray-700/50">
                            <td class="px-3 py-1.5 font-medium text-gray-700 dark:text-gray-300 whitespace-nowrap" title="{{ $category->name }}">
                                {{ $displayName($category->name) }}
                            </td>
                            @for($m = 1; $m <= 12; $m++)
                                @php
                                    $actualAmount = $actuals[$category->id][$m] ?? 0;
                                    $budgetKey = $category->id . '-' . $m;
                                    $budgetAmount = $budgets->get($budgetKey)->amount ?? 0;
                                    $variance = $actualAmount - $budgetAmount;
                                    $isCurrent = ($year == date('Y') && $m == $currentMonth);
                                @endphp
                                <td class="px-1 py-1 text-center {{ $isCurrent ? 'bg-blue-50 dark:bg-blue-900/10' : '' }}">
                                    {{-- Simple view (no budget) --}}
                                    <div x-show="!showBudget" class="py-1">
                                        @if($actualAmount > 0)
                                            <span class="text-green-600 dark:text-green-400 font-medium">
                                                {{ number_format($actualAmount, 0) }}
                                            </span>
                                        @else
                                            <span class="text-gray-400">—</span>
                                        @endif
                                    </div>

                                    {{-- Budget comparison view --}}
                                    <div x-show="showBudget" class="budget-cell space-y-0.5">
                                        {{-- Actual --}}
                                        <div class="text-xs font-semibold {{ $actualAmount > 0 ? 'text-green-600 dark:text-green-400' : 'text-gray-400' }}">
                                            {{ $actualAmount > 0 ? number_format($actualAmount, 0) : '—' }}
                                        </div>
                                        {{-- Budget (editable) --}}
                                        <div class="relative group">
                                            <input
                                                type="number"
                                                min="0"
                                                step="1"
                                                value="{{ $budgetAmount > 0 ? round($budgetAmount) : '' }}"
                                                placeholder="—"
                                                data-category="{{ $category->id }}"
                                                data-year="{{ $year }}"
                                                data-month="{{ $m }}"
                                                data-type="income"
                                                @change="saveBudgetCell($event)"
                                                class="budget-input w-full text-center text-xs rounded border border-transparent bg-indigo-50 dark:bg-indigo-900/20 text-indigo-700 dark:text-indigo-300 focus:border-indigo-400 focus:ring-1 focus:ring-indigo-300 focus:outline-none placeholder-gray-300 dark:placeholder-gray-600 px-1 py-0.5"
                                            />
                                        </div>
                                        {{-- Variance --}}
                                        @if($budgetAmount > 0)
                                            <div class="text-xs font-medium {{ $variance >= 0 ? 'text-green-600' : 'text-red-500' }}">
                                                {{ $variance >= 0 ? '+' : '' }}{{ number_format($variance, 0) }}
                                            </div>
                                        @else
                                            <div class="text-xs text-gray-300">·</div>
                                        @endif
                                    </div>

                                    {{-- Net after costs (interest rows only) --}}
                                    @php $net = $netInterest[$category->name][$m] ?? null; @endphp
                                    @if($net !== null && ($actualAmount > 0 || round($net) != 0))
                                        <div class="text-xs whitespace-nowrap {{ round($net) < 0 ? 'text-red-500' : 'text-gray-500 dark:text-gray-400' }}">
                                            net {{ number_format($net, 0) }}
                                        </div>
                                    @endif
                                </td>
                            @endfor
                            <td class="px-3 py-1.5 text-center font-bold bg-indigo-50 dark:bg-indigo-900/30 text-gray-800 dark:text-gray-200">
                                <div>{{ number_format($category->yearly_total, 0) }}</div>
                                @if(isset($netInterest[$category->name]))
                                    <div class="text-xs font-normal text-gray-500 dark:text-gray-400 whitespace-nowrap">
                                        net {{ number_format(array_sum($netInterest[$category->name]), 0) }}
                                    </div>
                                @endif
                                <div class="text-xs font-normal text-gray-400 dark:text-gray-500">
                                    {{ $category->yearly_percentage }}%
                                </div>
                                <div x-show="showBudget && {{ $category->yearly_budget > 0 ? 'true' : 'false' }}" class="text-xs font-normal text-indigo-500 dark:text-indigo-400">
                                    / {{ number_format($category->yearly_budget, 0) }}
                                </div>
                            </td>
                        </tr>
                    @endforeach

                    {{-- TOTAL INCOME --}}
                    <tr class="bg-green-200 dark:bg-green-800 font-bold text-gray-800 dark:text-gray-200">
                        <td class="px-3 py-2">TOTAL INCOME</td>
                        @for($m = 1; $m <= 12; $m++)
                            @php
                                $monthTotal = 0;
                                $monthBudgetTotal = 0;
                                foreach($incomeCategories as $cat) {
                                    $monthTotal += $actuals[$cat->id][$m] ?? 0;
                                    $key = $cat->id . '-' . $m;
                                    $monthBudgetTotal += $budgets->get($key)->amount ?? 0;
                                }
                                $monthNetVariance = $monthTotal - $monthBudgetTotal;
                            @endphp
                            <td class="px-2 py-2 text-center">
                                <div>{{ $monthTotal > 0 ? number_format($monthTotal, 0) : '—' }}</div>
                                <div x-show="showBudget && {{ $monthBudgetTotal > 0 ? 'true' : 'false' }}" class="text-xs font-normal {{ $monthNetVariance >= 0 ? 'text-green-700 dark:text-green-300' : 'text-red-600' }}">
                                    {{ $monthNetVariance >= 0 ? '+' : '' }}{{ number_format($monthNetVariance, 0) }}
                                </div>
                            </td>
                        @endfor
                        <td class="px-3 py-2 text-center bg-indigo-200 dark:bg-indigo-800">
                            {{ number_format($incomeCategories->sum('yearly_total'), 0) }}
                            <div x-show="showBudget && {{ $incomeCategories->sum('yearly_budget') > 0 ? 'true' : 'false' }}" class="text-xs font-normal text-indigo-700 dark:text-indigo-300">
                                / {{ number_format($incomeCategories->sum('yearly_budget'), 0) }}
                            </div>
                        </td>
                    </tr>

                    {{-- EXPENSES --}}
                    <tr class="bg-red-100 dark:bg-red-900">
                        <td colspan="14" class="p-2 font-bold text-gray-800 dark:text-gray-200">EXPENSES</td>
                    </tr>

                    @foreach($expenseCategoriesDisplay as $category)
                        <tr class="border-b hover:bg-gray-50 dark:hover:bg-gray-700/50">
                            <td class="px-3 py-1.5 font-medium text-gray-700 dark:text-gray-300 whitespace-nowrap" title="{{ $category->name }}">
                                <span class="inline-block w-2 h-2 rounded-full mr-1.5 align-middle {{ ($category->rule_group ?? 'needs') === 'wants' ? 'bg-amber-500' : 'bg-blue-500' }}"></span>
                                {{ $displayName($category->name) }}
                            </td>
                            @for($m = 1; $m <= 12; $m++)
                                @php
                                    $actualAmount = $actuals[$category->id][$m] ?? 0;
                                    $budgetKey = $category->id . '-' . $m;
                                    $budgetAmount = $budgets->get($budgetKey)->amount ?? 0;
                                    $variance = $actualAmount - $budgetAmount; // positive = over budget (bad for expenses)
                                    $isCurrent = ($year == date('Y') && $m == $currentMonth);
                                @endphp
                                <td class="px-1 py-1 text-center {{ $isCurrent ? 'bg-blue-50 dark:bg-blue-900/10' : '' }}">
                                    {{-- Simple view --}}
                                    <div x-show="!showBudget" class="py-1">
                                        @if($actualAmount > 0)
                                            <span class="text-red-600 dark:text-red-400 font-medium">
                                                {{ number_format($actualAmount, 0) }}
                                            </span>
                                        @else
                                            <span class="text-gray-400">—</span>
                                        @endif
                                    </div>

                                    {{-- Budget comparison view --}}
                                    <div x-show="showBudget" class="budget-cell space-y-0.5">
                                        {{-- Actual --}}
                                        <div class="text-xs font-semibold {{ $actualAmount > 0 ? 'text-red-600 dark:text-red-400' : 'text-gray-400' }}">
                                            {{ $actualAmount > 0 ? number_format($actualAmount, 0) : '—' }}
                                        </div>
                                        {{-- Budget (editable) --}}
                                        <div>
                                            <input
                                                type="number"
                                                min="0"
                                                step="1"
                                                value="{{ $budgetAmount > 0 ? round($budgetAmount) : '' }}"
                                                placeholder="—"
                                                data-category="{{ $category->id }}"
                                                data-year="{{ $year }}"
                                                data-month="{{ $m }}"
                                                data-type="expense"
                                                @change="saveBudgetCell($event)"
                                                class="budget-input w-full text-center text-xs rounded border border-transparent bg-indigo-50 dark:bg-indigo-900/20 text-indigo-700 dark:text-indigo-300 focus:border-indigo-400 focus:ring-1 focus:ring-indigo-300 focus:outline-none placeholder-gray-300 dark:placeholder-gray-600 px-1 py-0.5"
                                            />
                                        </div>
                                        {{-- Variance: for expenses, positive = over = red --}}
                                        @if($budgetAmount > 0)
                                            <div class="text-xs font-medium {{ $variance <= 0 ? 'text-green-600' : 'text-red-500' }}">
                                                {{ $variance >= 0 ? '+' : '' }}{{ number_format($variance, 0) }}
                                            </div>
                                        @else
                                            <div class="text-xs text-gray-300">·</div>
                                        @endif
                                    </div>
                                </td>
                            @endfor
                            <td class="px-3 py-1.5 text-center font-bold bg-indigo-50 dark:bg-indigo-900/30 text-gray-800 dark:text-gray-200">
                                <div>{{ number_format($category->yearly_total, 0) }}</div>
                                <div class="text-xs font-normal text-gray-400 dark:text-gray-500">
                                    {{ $category->yearly_percentage }}%
                                </div>
                                <div x-show="showBudget && {{ $category->yearly_budget > 0 ? 'true' : 'false' }}" class="text-xs font-normal text-indigo-500 dark:text-indigo-400">
                                    / {{ number_format($category->yearly_budget, 0) }}
                                </div>
                            </td>
                        </tr>
                    @endforeach

                    {{-- TOTAL EXPENSES --}}
                    <tr class="bg-red-200 dark:bg-red-800 font-bold text-gray-800 dark:text-gray-200">
                        <td class="px-3 py-2">TOTAL EXPENSES</td>
                        @for($m = 1; $m <= 12; $m++)
                            @php
                                $monthTotal = 0;
                                $monthBudgetTotal = 0;
                                foreach($expenseCategories as $cat) {
                                    $monthTotal += $actuals[$cat->id][$m] ?? 0;
                                    $key = $cat->id . '-' . $m;
                                    $monthBudgetTotal += $budgets->get($key)->amount ?? 0;
                                }
                                $monthNetVariance = $monthTotal - $monthBudgetTotal; // positive = over budget (bad)
                            @endphp
                            <td class="px-2 py-2 text-center">
                                <div>{{ $monthTotal > 0 ? number_format($monthTotal, 0) : '—' }}</div>
                                <div x-show="showBudget && {{ $monthBudgetTotal > 0 ? 'true' : 'false' }}" class="text-xs font-normal {{ $monthNetVariance <= 0 ? 'text-green-700 dark:text-green-300' : 'text-red-700 dark:text-red-300' }}">
                                    {{ $monthNetVariance >= 0 ? '+' : '' }}{{ number_format($monthNetVariance, 0) }}
                                </div>
                            </td>
                        @endfor
                        <td class="px-3 py-2 text-center bg-indigo-200 dark:bg-indigo-800">
                            {{ number_format($expenseCategories->sum('yearly_total'), 0) }}
                            <div x-show="showBudget && {{ $expenseCategories->sum('yearly_budget') > 0 ? 'true' : 'false' }}" class="text-xs font-normal text-indigo-700 dark:text-indigo-300">
                                / {{ number_format($expenseCategories->sum('yearly_budget'), 0) }}
                            </div>
                        </td>
                    </tr>

                    {{-- NET INCOME --}}
                    <tr class="bg-blue-200 dark:bg-blue-800 font-bold text-gray-800 dark:text-gray-200">
                        <td class="px-3 py-2">NET INCOME</td>
                        @for($m = 1; $m <= 12; $m++)
                            @php
                                $monthIncome = 0;
                                $monthIncomeBudget = 0;
                                foreach($incomeCategories as $cat) {
                                    $monthIncome += $actuals[$cat->id][$m] ?? 0;
                                    $key = $cat->id . '-' . $m;
                                    $monthIncomeBudget += $budgets->get($key)->amount ?? 0;
                                }

                                $monthExpense = 0;
                                $monthExpenseBudget = 0;
                                foreach($expenseCategories as $cat) {
                                    $monthExpense += $actuals[$cat->id][$m] ?? 0;
                                    $key = $cat->id . '-' . $m;
                                    $monthExpenseBudget += $budgets->get($key)->amount ?? 0;
                                }

                                $netAmount = $monthIncome - $monthExpense;
                                $netBudget = $monthIncomeBudget - $monthExpenseBudget;
                                $netVariance = $netAmount - $netBudget;
                            @endphp
                            <td class="px-2 py-2 text-center">
                                @if($netAmount != 0)
                                    <div class="{{ $netAmount < 0 ? 'text-red-600' : 'text-green-600' }}">
                                        {{ number_format($netAmount, 0) }}
                                    </div>
                                    <div x-show="showBudget && {{ $netBudget != 0 ? 'true' : 'false' }}" class="text-xs font-normal {{ $netVariance >= 0 ? 'text-green-700 dark:text-green-300' : 'text-red-700 dark:text-red-300' }}">
                                        {{ $netVariance >= 0 ? '+' : '' }}{{ number_format($netVariance, 0) }}
                                    </div>
                                @else
                                    <span class="text-gray-400">—</span>
                                @endif
                            </td>
                        @endfor
                        <td class="px-3 py-2 text-center bg-indigo-200 dark:bg-indigo-800">
                            @php
                                $yearlyNet = $incomeCategories->sum('yearly_total') - $expenseCategories->sum('yearly_total');
                                $yearlyNetBudget = $incomeCategories->sum('yearly_budget') - $expenseCategories->sum('yearly_budget');
                                $yearlyNetVariance = $yearlyNet - $yearlyNetBudget;
                            @endphp
                            <div class="{{ $yearlyNet < 0 ? 'text-red-600' : 'text-green-600' }}">
                                {{ number_format($yearlyNet, 0) }}
                            </div>
                            <div x-show="showBudget && {{ $yearlyNetBudget != 0 ? 'true' : 'false' }}" class="text-xs font-normal {{ $yearlyNetVariance >= 0 ? 'text-green-700' : 'text-red-700' }}">
                                {{ $yearlyNetVariance >= 0 ? '+' : '' }}{{ number_format($yearlyNetVariance, 0) }}
                            </div>
                        </td>
                    </tr>
                    @if(array_sum($referrerOwedByMonth) > 0)
                        <tr class="bg-amber-50 dark:bg-amber-900/20 border-t border-amber-200">
                            <td class="px-3 py-2 text-sm italic text-amber-700 dark:text-amber-300">Referrer share owed</td>
                            @for($m = 1; $m <= 12; $m++)
                                <td class="px-2 py-2 text-center text-sm">
                                    @if(($referrerOwedByMonth[$m] ?? 0) > 0)
                                        <span class="text-amber-700 font-medium">−{{ number_format($referrerOwedByMonth[$m], 0) }}</span>
                                    @else
                                        <span class="text-gray-400">—</span>
                                    @endif
                                </td>
                            @endfor
                            <td class="px-3 py-2 text-center text-sm font-semibold bg-amber-100 text-amber-700">
                                −{{ number_format(array_sum($referrerOwedByMonth), 0) }}
                            </td>
                        </tr>
                        <tr class="bg-blue-50 dark:bg-blue-900/20 font-semibold text-gray-800 dark:text-gray-200">
                            <td class="px-3 py-2 text-sm whitespace-nowrap">Net after referrer share</td>
                            @for($m = 1; $m <= 12; $m++)
                                @php
                                    $monthIncome = $incomeCategories->sum(fn ($c) => $actuals[$c->id][$m] ?? 0);
                                    $monthExpense = $expenseCategories->sum(fn ($c) => $actuals[$c->id][$m] ?? 0);
                                    $netAfterShare = $monthIncome - $monthExpense - ($referrerOwedByMonth[$m] ?? 0);
                                @endphp
                                <td class="px-2 py-2 text-center text-sm">
                                    @if($netAfterShare != 0)
                                        <span class="{{ $netAfterShare < 0 ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400' }}">
                                            {{ number_format($netAfterShare, 0) }}
                                        </span>
                                    @else
                                        <span class="text-gray-400">—</span>
                                    @endif
                                </td>
                            @endfor
                            @php
                                $yearlyNetAfterShare = $incomeCategories->sum('yearly_total')
                                    - $expenseCategories->sum('yearly_total')
                                    - array_sum($referrerOwedByMonth);
                            @endphp
                            <td class="px-3 py-2 text-center text-sm bg-indigo-100 dark:bg-indigo-900/40">
                                <span class="{{ $yearlyNetAfterShare < 0 ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400' }}">
                                    {{ number_format($yearlyNetAfterShare, 0) }}
                                </span>
                            </td>
                        </tr>
                    @endif

                    {{-- SAVINGS WITHDRAWALS (Context Row) --}}
                    @if($savingsWithdrawals->count() > 0)
                        <tr class="bg-purple-50 dark:bg-purple-900/20 border-t-2 border-purple-200 dark:border-purple-800">
                            <td class="px-3 py-2 text-sm italic text-purple-700 dark:text-purple-300 flex items-center gap-2">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                </svg>
                                Savings Used
                            </td>
                            @for($m = 1; $m <= 12; $m++)
                                @php
                                    $savingsUsed = $savingsWithdrawals[$m]->total ?? 0;
                                @endphp
                                <td class="px-2 py-2 text-center text-sm">
                                    @if($savingsUsed > 0)
                                        <span class="text-purple-600 dark:text-purple-400 font-medium">
                                            {{ number_format($savingsUsed, 0) }}
                                        </span>
                                    @else
                                        <span class="text-gray-400">—</span>
                                    @endif
                                </td>
                            @endfor
                            <td class="px-3 py-2 text-center text-sm font-semibold bg-purple-100 dark:bg-purple-900/40 text-purple-700 dark:text-purple-300">
                                {{ number_format($savingsWithdrawals->sum('total'), 0) }}
                            </td>
                        </tr>
                    @endif
                    </tbody>
                </table>
            </div>

        </div>

        {{-- 50/30/20 Rule (Desktop only — the mobile card view above already
             renders this per-month inside each month's card, tied to
             `selectedMonth`. Without the `hidden lg:block` here, this
             duplicate block would also render on mobile, always pinned to
             $currentMonth regardless of which month tab is selected. --}}
        <section class="hidden lg:block rounded-lg bg-white dark:bg-gray-800 p-4 sm:p-6 shadow-sm space-y-4">
            <div class="flex items-center justify-between">
                <div>
                    <h3 class="text-base sm:text-lg font-semibold text-gray-800 dark:text-gray-200">
                        50/30/20 Rule
                    </h3>
                    <p class="text-xs text-gray-500">
                        {{ \Carbon\Carbon::create()->month($currentMonth)->format('F') }} {{ $year }} vs. target
                    </p>
                </div>
            </div>

            @php $rule = $budgetRule[$currentMonth]; @endphp

            @foreach([
                ['label' => 'Needs', 'target' => 50, 'actual' => $rule->needs_pct, 'amount' => $rule->needs, 'target_amount' => $rule->needs_target, 'color' => 'blue', 'bad_if' => 'over'],
                ['label' => 'Wants', 'target' => 30, 'actual' => $rule->wants_pct, 'amount' => $rule->wants, 'target_amount' => $rule->wants_target, 'color' => 'amber', 'bad_if' => 'over'],
                ['label' => 'Savings', 'target' => 20, 'actual' => $rule->savings_pct, 'amount' => $rule->savings, 'target_amount' => $rule->savings_target, 'color' => 'green', 'bad_if' => 'under'],
            ] as $row)
                @php
                    $isBad = $row['bad_if'] === 'over' ? $row['actual'] > $row['target'] : $row['actual'] < $row['target'];
                @endphp
                <div>
                    <div class="flex items-center justify-between text-sm mb-1">
                        <span class="font-medium text-gray-700 dark:text-gray-300">{{ $row['label'] }} <span class="text-gray-400">({{ $row['target'] }}% target)</span></span>
                        <span class="font-semibold {{ $isBad ? 'text-red-500' : 'text-gray-700 dark:text-gray-300' }}">
                            {{ number_format($row['amount'], 0) }} ({{ $row['actual'] }}%)
                        </span>
                    </div>
                    <div class="w-full bg-gray-100 dark:bg-gray-700 rounded-full h-2">
                        <div class="bg-{{ $row['color'] }}-500 h-2 rounded-full" style="width: {{ min(100, $row['actual']) }}%"></div>
                    </div>
                    <p class="text-xs text-gray-400 mt-0.5">Target: {{ number_format($row['target_amount'], 0) }}</p>
                </div>
            @endforeach

            @if($rule->income == 0)
                <p class="text-xs text-amber-600">No income recorded for {{ \Carbon\Carbon::create()->month($currentMonth)->format('F') }} yet — percentages will show once income lands.</p>
            @endif
        </section>

        {{-- Liabilities --}}
        <section class="rounded-lg bg-white dark:bg-gray-800 p-4 sm:p-6 shadow-sm space-y-4">
            <div class="flex items-center justify-between">
                <h3 class="text-base sm:text-lg font-semibold text-gray-800 dark:text-gray-200">
                    Liabilities & Loans
                </h3>
                <a href="{{ route('loans.index') }}"
                   class="text-xs sm:text-sm text-blue-600 hover:text-blue-800">
                    View all →
                </a>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 sm:gap-4">
                <div class="rounded-lg border-l-4 border-purple-500 bg-purple-50 dark:bg-purple-900/20 p-3 sm:p-4">
                    <p class="text-xs text-gray-500 mb-1">Loans Taken ({{ $year }})</p>
                    <p class="text-lg sm:text-xl font-bold text-purple-600">
                        {{ number_format($loanStats['disbursed']) }}
                    </p>
                </div>

                <div class="rounded-lg border-l-4 border-orange-500 bg-orange-50 dark:bg-orange-900/20 p-3 sm:p-4">
                    <p class="text-xs text-gray-500 mb-1">Loan Payments ({{ $year }})</p>
                    <p class="text-lg sm:text-xl font-bold text-orange-600">
                        {{ number_format($loanStats['payments']) }}
                    </p>
                </div>

                <div class="rounded-lg border-l-4 border-red-500 bg-red-50 dark:bg-red-900/20 p-3 sm:p-4">
                    <p class="text-xs text-gray-500 mb-1">Active Loan Balance</p>
                    <p class="text-lg sm:text-xl font-bold text-red-600">
                        {{ number_format($loanStats['active_balance']) }}
                    </p>
                </div>
            </div>
        </section>

    </div>

    {{-- Modal for All Years --}}
    <div
        x-data="{ open: false }"
        @open-all-years-modal.window="open = true"
        x-show="open"
        x-cloak
        class="fixed inset-0 z-50 overflow-y-auto"
        style="display: none;"
    >
        <div class="flex items-center justify-center min-h-screen px-4">
            <div
                x-show="open"
                x-transition:enter="ease-out duration-300"
                x-transition:enter-start="opacity-0"
                x-transition:enter-end="opacity-100"
                x-transition:leave="ease-in duration-200"
                x-transition:leave-start="opacity-100"
                x-transition:leave-end="opacity-0"
                @click="open = false"
                class="fixed inset-0 bg-gray-500 bg-opacity-75 transition-opacity"
            ></div>

            <div
                x-show="open"
                x-transition:enter="ease-out duration-300"
                x-transition:enter-start="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95"
                x-transition:enter-end="opacity-100 translate-y-0 sm:scale-100"
                x-transition:leave="ease-in duration-200"
                x-transition:leave-start="opacity-100 translate-y-0 sm:scale-100"
                x-transition:leave-end="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95"
                class="relative bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-md w-full"
            >
                <div class="p-6">
                    <div class="flex items-center justify-between mb-4">
                        <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100">
                            Select Year
                        </h3>
                        <button
                            @click="open = false"
                            class="text-gray-400 hover:text-gray-500"
                        >
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                            </svg>
                        </button>
                    </div>

                    <div class="grid grid-cols-3 gap-2 max-h-96 overflow-y-auto">
                        @for($y = $maxYear; $y >= $minYear; $y--)
                            <a
                                href="{{ url('budgets/' . $y) }}"
                                class="flex items-center justify-center px-4 py-3 text-sm font-medium rounded-lg border transition {{ $y == $year ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white dark:bg-gray-700 text-gray-700 dark:text-gray-300 border-gray-300 dark:border-gray-600 hover:bg-gray-50 dark:hover:bg-gray-600' }}"
                            >
                                {{ $y }}
                            </a>
                        @endfor
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Save notification toast --}}
    <div
        x-data
        @budget-saved.window="
            $el.classList.remove('opacity-0', 'translate-y-2');
            $el.classList.add('opacity-100', 'translate-y-0');
            setTimeout(() => {
                $el.classList.remove('opacity-100', 'translate-y-0');
                $el.classList.add('opacity-0', 'translate-y-2');
            }, 2000)
        "
        class="fixed bottom-6 right-6 z-50 bg-green-600 text-white text-sm font-medium px-4 py-2 rounded-lg shadow-lg opacity-0 translate-y-2 transition-all duration-300 pointer-events-none"
    >
        Budget saved ✓
    </div>

    <style>
        .scrollbar-hide::-webkit-scrollbar { display: none; }
        .scrollbar-hide { -ms-overflow-style: none; scrollbar-width: none; }

        .budget-cell { min-width: 60px; }

        /* Hide number input spinners */
        .budget-input::-webkit-outer-spin-button,
        .budget-input::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }
        .budget-input[type=number] { -moz-appearance: textfield; }

        /* Subtle pulse on saving */
        .budget-input.saving { animation: pulse 0.6s ease-in-out; }
        @keyframes pulse {
            0%, 100% { opacity: 1; }
            50% { opacity: 0.5; }
        }
    </style>

    <script>
        function budgetPage() {
            return {
                showBudget: false,

                async saveBudgetCell(event) {
                    const input = event.target;
                    const amount = parseFloat(input.value) || 0;

                    input.classList.add('saving');

                    try {
                        const response = await fetch('{{ route("budgets.save-cell") }}', {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                                'Accept': 'application/json',
                            },
                            body: JSON.stringify({
                                category_id: input.dataset.category,
                                year:        input.dataset.year,
                                month:       input.dataset.month,
                                amount:      amount,
                            }),
                        });

                        const data = await response.json();

                        if (data.success) {
                            window.dispatchEvent(new CustomEvent('budget-saved'));
                            // Update input to the saved value (in case server rounded it)
                            if (data.budget && data.budget.amount) {
                                input.value = Math.round(data.budget.amount);
                            }
                        } else {
                            console.error('Budget save failed', data);
                        }
                    } catch (err) {
                        console.error('Budget save error', err);
                    } finally {
                        input.classList.remove('saving');
                    }
                },
            };
        }
    </script>

    <x-floating-action-button :quickAccount="$accounts->first()" />
</x-app-layout>
