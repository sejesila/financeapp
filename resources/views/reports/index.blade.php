<x-app-layout>
    <x-slot name="header">
        <div>
            <h2 class="text-lg md:text-xl font-semibold text-gray-800 dark:text-gray-200">
                Reports
            </h2>
            <p class="text-xs md:text-sm text-gray-500">
                Analyze your spending patterns and trends
            </p>
        </div>
    </x-slot>

    <div class="mx-auto mt-4 md:mt-8 max-w-7xl space-y-6 md:space-y-8 px-4 md:px-0">

        {{-- Filters --}}
        <div class="rounded-lg border bg-white p-4 md:p-5 shadow-sm">
            <form method="GET"
                  action="{{ route('reports.index') }}"
                  x-data="{
                      open: false,
                      filter: '{{ $filter }}',
                      labels: {
                          this_month: 'This Month',
                          last_month: 'Last Month',
                          this_year:  'This Year',
                          last_year:  'Last Year',
                          custom:     'Custom Range',
                      },
                      select(value) {
                          this.filter = value;
                          this.open = false;
                          toggleCustomDates(value);
                          const isMobile = window.innerWidth < 768;
                          if (value !== 'custom' && !isMobile) {
                              // Desktop: preset picks navigate immediately, no Apply needed
                              window.location = '{{ route('reports.index') }}?filter=' + value;
                          }
                          // Mobile (or custom range): leave Apply visible so the
                          // user can confirm before the page reloads.
                      }
                  }"
                  class="flex flex-col md:flex-row md:flex-wrap items-start md:items-end gap-4">

                <div class="w-full md:w-auto">
                    <label class="block text-sm font-medium text-gray-700 mb-1">
                        Time Period
                    </label>

                    <div
                        @mouseenter="open = true"
                        @mouseleave="open = false"
                        @click.outside="open = false"
                        class="relative w-full md:w-56"
                    >
                        <button type="button"
                                @click="open = !open"
                                class="w-full md:w-auto rounded-md border border-gray-300 text-sm focus:border-indigo-500 focus:ring-indigo-500 px-3 py-2 text-left flex justify-between items-center gap-2 bg-white">
                            <span x-text="labels[filter]"></span>
                            <svg class="w-4 h-4 text-gray-400 flex-shrink-0" fill="none" viewBox="0 0 24 24"
                                 stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                      d="M19 9l-7 7-7-7"/>
                            </svg>
                        </button>

                        <ul x-show="open"
                            x-transition
                            x-cloak
                            class="absolute z-20 mt-1 w-full rounded-md border border-gray-200 bg-white shadow-lg text-sm overflow-hidden">
                            <template x-for="(label, value) in labels" :key="value">
                                <li @click="select(value)"
                                    :class="{ 'bg-indigo-50': filter === value }"
                                    class="px-3 py-2 cursor-pointer hover:bg-indigo-100"
                                    x-text="label">
                                </li>
                            </template>
                        </ul>

                        {{-- Hidden input keeps 'filter' in the form submission --}}
                        <input type="hidden" name="filter" :value="filter">
                    </div>
                </div>

                <div id="customDates"
                     x-show="filter === 'custom'"
                     x-cloak
                     class="w-full flex flex-col md:flex-row gap-4">
                    <div class="flex-1 md:flex-initial">
                        <label class="block text-sm font-medium mb-1">Start</label>
                        <input type="date"
                               name="start_date"
                               value="{{ request('start_date') }}"
                               class="w-full rounded-md border border-gray-300 text-sm px-3 py-2">
                    </div>

                    <div class="flex-1 md:flex-initial">
                        <label class="block text-sm font-medium mb-1">End</label>
                        <input type="date"
                               name="end_date"
                               value="{{ request('end_date') }}"
                               class="w-full rounded-md border border-gray-300 text-sm px-3 py-2">
                    </div>
                </div>

                {{--
                    Apply button only needed when:
                    - Custom range is selected (dates need manual confirmation), or
                    - We're on a mobile viewport (select() skips auto-navigate there
                      as a safety net against accidental taps).
                    On desktop, picking a preset in the dropdown navigates immediately.
                --}}
                <button type="submit"
                        x-show="filter === 'custom' || isMobileWidth"
                        x-data="{ isMobileWidth: window.innerWidth < 768 }"
                        x-init="window.addEventListener('resize', () => isMobileWidth = window.innerWidth < 768)"
                        x-cloak
                        class="w-full md:w-auto rounded-md bg-indigo-600 px-6 py-2 text-sm font-medium text-white hover:bg-indigo-700 transition">
                    Apply
                </button>
            </form>
        </div>

        {{-- Summary Cards --}}
        {{-- Each card compares to the previous period. For income, net and interest an
             increase is good (green); for expenses an increase is bad (red). --}}
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 md:gap-6">
            <x-report-card
                title="Total Income"
                :value="$totalIncome"
                color="green">
                @if($incomeChange !== null)
                    <p class="text-xs mt-1 {{ $incomeChange >= 0 ? 'text-green-500' : 'text-red-500' }}">
                        {{ $incomeChange >= 0 ? '↑' : '↓' }} {{ abs($incomeChange) }}% vs previous
                    </p>
                @endif
            </x-report-card>

            <x-report-card
                title="Total Expenses"
                :value="$totalExpenses"
                color="red">
                @if($expenseChange !== null)
                    <p class="text-xs mt-1 {{ $expenseChange > 0 ? 'text-red-500' : 'text-green-500' }}">
                        {{ $expenseChange > 0 ? '↑' : '↓' }} {{ abs($expenseChange) }}% vs previous
                    </p>
                @endif
            </x-report-card>

            <x-report-card
                title="Net Cash Flow"
                :value="$netCashFlow"
                :color="$netCashFlow >= 0 ? 'blue' : 'orange'">
                <p class="text-xs mt-1 text-gray-500">{{ $netCashFlow >= 0 ? 'Surplus' : 'Deficit' }}</p>
                @if($netChange !== null)
                    <p class="text-xs mt-0.5 {{ $netChange >= 0 ? 'text-green-500' : 'text-red-500' }}">
                        {{ $netChange >= 0 ? '↑' : '↓' }} {{ abs($netChange) }}% vs previous
                    </p>
                @endif
            </x-report-card>

            <x-report-card
                title="Net Interest This Period"
                :value="$interestIncome['net']"
                :color="$interestIncome['net'] >= 0 ? 'green' : 'orange'">
                @if($interestIncome['total'] > 0 || $interestIncome['deductions'] > 0)
                    <p class="text-xs mt-1 text-gray-500">
                        Gross: {{ number_format($interestIncome['total'], 0) }}
                        &bull; Deductions: {{ number_format($interestIncome['deductions'], 0) }}
                    </p>
                    <p class="text-xs mt-0.5 text-gray-500">
                        Net savings: {{ number_format($interestIncome['savings_net'], 0) }}
                        &bull; Net loans: {{ number_format($interestIncome['loan_net'], 0) }}
                    </p>
                @endif
                @if($interestChange !== null)
                    <p class="text-xs mt-0.5 {{ $interestChange >= 0 ? 'text-green-500' : 'text-red-500' }}">
                        {{ $interestChange >= 0 ? '↑' : '↓' }} {{ abs($interestChange) }}% vs previous
                    </p>
                @endif
            </x-report-card>
        </div>
        @if($referrerShareOwed > 0)
            <div class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">
                Referrer share still owed on loans closed this period:
                <strong>{{ number_format($referrerShareOwed) }}</strong>.
                Net cash flow after it:
                <strong>{{ number_format($netCashFlow - $referrerShareOwed) }}</strong>
            </div>
        @endif
        {{-- Salary → Savings Rate --}}
        @if(!empty($salarySavingsRate))
            <div class="rounded-lg border bg-white p-4 md:p-6 shadow-sm">
                <h3 class="text-base md:text-lg font-semibold mb-1">💰 Salary Saved to Savings</h3>
                <p class="text-xs text-gray-500 mb-4">
                    Transfers to savings accounts within 48 hours of receiving salary
                </p>

                <div class="space-y-3">
                    @foreach($salarySavingsRate as $entry)
                        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between
                            p-3 bg-gray-50 rounded gap-2">
                            <div class="min-w-0">
                                <p class="text-sm font-medium">{{ $entry['salary_date'] }}</p>
                                <p class="text-xs text-gray-500">
                                    Salary: {{ number_format($entry['salary_amount'], 0) }}
                                </p>
                            </div>
                            <div class="sm:text-right">
                                <p class="text-sm font-semibold
                            {{ $entry['savings_percentage'] >= 20 ? 'text-green-600' : 'text-amber-600' }}">
                                    {{ $entry['savings_percentage'] }}% saved
                                </p>
                                <p class="text-xs text-gray-500">
                                    {{ number_format($entry['saved_amount'], 0) }} moved
                                </p>
                            </div>
                        </div>
                    @endforeach
                </div>

                @php
                    $avgSaved = collect($salarySavingsRate)->avg('savings_percentage');
                @endphp
                @if(count($salarySavingsRate) > 1)
                    <div class="mt-4 pt-3 border-t text-sm text-gray-600">
                        Average saved: <span class="font-semibold">{{ round($avgSaved, 1) }}%</span>
                        across {{ count($salarySavingsRate) }} salary payment(s)
                    </div>
                @endif
            </div>
        @endif

        {{-- Interest Income Trend --}}
        <div class="rounded-lg border bg-white p-4 md:p-6 shadow-sm">
            <h3 class="text-base md:text-lg font-semibold mb-1">
                Interest Income: Gross vs Net
            </h3>
            <p class="text-xs text-gray-500 mb-4">
                Net is after savings expenses, loan costs and referrer share. {{ $interestTrend['labels'][0] }} to {{ $interestTrend['labels'][11] }}
            </p>

            <div class="relative h-64 md:h-72">
                <canvas id="interestTrendChart"></canvas>
            </div>
        </div>

        {{-- Charts --}}
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 md:gap-6">

            {{-- Spending by Category --}}
            <div class="rounded-lg border bg-white p-4 md:p-6 shadow-sm">
                <h3 class="text-base md:text-lg font-semibold mb-4">
                    Spending by Category
                </h3>

                <div class="h-64 md:h-72">
                    <canvas id="categoryPieChart"></canvas>
                </div>

                <div class="mt-4 space-y-2 text-xs md:text-sm">
                    @forelse($topCategories as $category)
                        <div class="flex justify-between items-center">
                            <span class="truncate">{{ $category->name }}</span>
                            <span class="font-medium text-right ml-2">
                                {{ number_format($category->total) }}
                                ({{ $totalExpenses > 0 ? round(($category->total / $totalExpenses) * 100, 1) : 0 }}%)
                            </span>
                        </div>
                    @empty
                        <p class="text-gray-500 text-center">
                            No expense data available
                        </p>
                    @endforelse
                </div>
            </div>

            {{-- Income vs Expenses --}}
            <div class="rounded-lg border bg-white p-4 md:p-6 shadow-sm">
                <h3 class="text-base md:text-lg font-semibold mb-4">
                    Income vs Expenses
                </h3>

                <div class="h-64 md:h-72">
                    <canvas id="incomeExpenseChart"></canvas>
                </div>
            </div>
        </div>

    </div>

    {{-- Scripts --}}
    {{-- Alpine.js is already loaded in the app layout (x-app-layout) — don't load it again here. --}}
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>

    <script>
        // Kept for compatibility — no longer wired to a native <select> onchange,
        // but still called from Alpine's select() so the #customDates block
        // (and this function, if referenced elsewhere) keeps working.
        function toggleCustomDates(value) {
            const el = document.getElementById('customDates');
            if (el) {
                el.classList.toggle('hidden', value !== 'custom');
            }
        }

        new Chart(document.getElementById('interestTrendChart'), {
            type: 'line',
            data: {
                labels: @json($interestTrend['labels']),
                datasets: [
                    {
                        label: 'Net interest',
                        data: @json($interestTrend['net']),
                        borderColor: '#15803D',
                        backgroundColor: '#15803D',
                        borderWidth: 3
                    },
                    {
                        label: 'Gross interest',
                        data: @json($interestTrend['gross']),
                        borderColor: '#9CA3AF',
                        backgroundColor: '#9CA3AF',
                        borderWidth: 2,
                        borderDash: [6, 4]
                    },
                    {
                        label: 'Net loans',
                        data: @json($interestTrend['loans']),
                        borderColor: '#6366F1',
                        backgroundColor: '#6366F1',
                        borderWidth: 2
                    },
                    {
                        label: 'Net savings',
                        data: @json($interestTrend['savings']),
                        borderColor: '#F59E0B',
                        backgroundColor: '#F59E0B',
                        borderWidth: 2
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: {mode: 'index', intersect: false},
                elements: {
                    line: {cubicInterpolationMode: 'monotone'},
                    point: {radius: 3, hoverRadius: 5}
                },
                plugins: {
                    legend: {
                        position: 'top',
                        labels: {boxWidth: 12, font: {size: window.innerWidth < 768 ? 10 : 12}}
                    },
                    tooltip: {
                        callbacks: {
                            label: (ctx) => ctx.dataset.label + ': ' + Math.round(ctx.parsed.y).toLocaleString()
                        }
                    }
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        ticks: {callback: (value) => value.toLocaleString()}
                    }
                }
            }
        });

        new Chart(document.getElementById('categoryPieChart'), {
            type: 'pie',
            data: {
                labels: @json($expensesByCategory->pluck('name')),
                datasets: [{
                    data: @json($expensesByCategory->pluck('total')),
                    backgroundColor: [
                        '#3B82F6', '#EF4444', '#10B981', '#F59E0B', '#8B5CF6',
                        '#EC4899', '#14B8A6', '#F97316', '#6366F1', '#84CC16'
                    ]
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: true,
                plugins: {
                    legend: {
                        position: window.innerWidth < 768 ? 'bottom' : 'right',
                        labels: {font: {size: window.innerWidth < 768 ? 10 : 12}}
                    }
                }
            }
        });

        new Chart(document.getElementById('incomeExpenseChart'), {
            type: 'bar',
            data: {
                labels: ['Income', 'Expenses', 'Net'],
                datasets: [{
                    data: [
                        {{ $totalIncome }},
                        {{ $totalExpenses }},
                        {{ abs($netCashFlow) }}
                    ],
                    backgroundColor: [
                        '#10B981',
                        '#EF4444',
                        '{{ $netCashFlow >= 0 ? "#3B82F6" : "#F59E0B" }}'
                    ]
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: true,
                plugins: {legend: {display: false}},
                scales: {y: {beginAtZero: true}}
            }
        });
    </script>
    <x-floating-action-button :quickAccount="$accounts->first()"/>
</x-app-layout>
