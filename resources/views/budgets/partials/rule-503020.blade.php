{{-- resources/views/budgets/partials/rule-503020.blade.php --}}
<section
    x-data="rule503020(@js($ruleMonths), {{ (int) $year }}, {{ (int) $currentMonth }}, {{ (int) date('Y') }})"
    class="rounded-lg bg-white dark:bg-gray-800 p-4 sm:p-6 shadow-sm space-y-4"
>
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h3 class="text-base sm:text-lg font-semibold text-gray-800 dark:text-gray-200">50/30/20 Rule</h3>
            <p class="text-xs text-gray-500"><span x-text="label"></span> vs. target</p>
        </div>

        <div class="flex flex-wrap gap-1">
            <template x-for="option in modes" :key="option.value">
                <button
                    type="button"
                    @click="setMode(option.value)"
                    :class="mode === option.value ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-300 border-gray-300 dark:border-gray-600'"
                    class="rounded-md border px-3 py-1 text-xs font-medium transition"
                    x-text="option.label"
                ></button>
            </template>
        </div>
    </div>

    {{-- Previous / next, and month jump --}}
    <div x-show="step > 0" class="flex items-center gap-2">
        <button type="button" @click="move(-1)" :disabled="!canMove(-1)" aria-label="Previous period"
                class="rounded-md border border-gray-300 dark:border-gray-600 px-3 py-1 text-sm text-gray-700 dark:text-gray-300 disabled:opacity-30">←</button>

        <select x-show="mode === 'month'" x-model.number="anchor" aria-label="Month"
                class="rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-300 py-1 text-sm">
            @foreach(array_reverse(array_keys($ruleMonths)) as $key)
                @php [$optionYear, $optionMonth] = array_map('intval', explode('-', $key)); @endphp
                <option value="{{ $optionYear * 12 + $optionMonth - 1 }}">{{ \Carbon\Carbon::create($optionYear, $optionMonth, 1)->format('M Y') }}</option>
            @endforeach
        </select>

        <button type="button" @click="move(1)" :disabled="!canMove(1)" aria-label="Next period"
                class="rounded-md border border-gray-300 dark:border-gray-600 px-3 py-1 text-sm text-gray-700 dark:text-gray-300 disabled:opacity-30">→</button>
    </div>

    {{-- Custom range --}}
    <div x-show="mode === 'custom'" class="flex flex-wrap items-center gap-2 text-sm text-gray-600 dark:text-gray-400">
        @foreach(['from' => 'From', 'to' => 'To'] as $field => $text)
            <label class="flex items-center gap-2">
                {{ $text }}
                <select x-model.number="{{ $field }}"
                        class="rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-300 py-1 text-sm">
                    @foreach(array_keys($ruleMonths) as $key)
                        @php [$optionYear, $optionMonth] = array_map('intval', explode('-', $key)); @endphp
                        <option value="{{ $optionYear * 12 + $optionMonth - 1 }}">{{ \Carbon\Carbon::create($optionYear, $optionMonth, 1)->format('M Y') }}</option>
                    @endforeach
                </select>
            </label>
        @endforeach
    </div>

    <p class="text-sm text-gray-600 dark:text-gray-400">
        Income: <span class="font-semibold text-gray-800 dark:text-gray-200" x-text="format(totals.income)"></span>
    </p>

    <template x-for="row in rows" :key="row.label">
        <div>
            <div class="flex items-center justify-between text-sm mb-1">
                <span class="font-medium text-gray-700 dark:text-gray-300">
                    <span x-text="row.label"></span>
                    <span class="text-gray-400" x-text="`(${row.target}% target)`"></span>
                </span>
                <span class="font-semibold" :class="row.bad ? 'text-red-500' : 'text-gray-700 dark:text-gray-300'"
                      x-text="`${format(row.amount)} (${row.pct === null ? '—' : row.pct + '%'})`"></span>
            </div>
            <div class="w-full bg-gray-100 dark:bg-gray-700 rounded-full h-2">
                <div class="h-2 rounded-full transition-all" :class="row.bar" :style="`width: ${Math.min(100, row.pct ?? 0)}%`"></div>
            </div>
            <p class="text-xs text-gray-400 mt-0.5" x-text="`Target: ${format(row.targetAmount)}`"></p>
        </div>
    </template>

    <p x-show="totals.income <= 0" class="text-xs text-amber-600">
        No income recorded for this period, so there are no percentages to show.
    </p>

    {{-- Month-by-month view for longer periods --}}
    <div x-show="activeMonths.length > 1" class="overflow-x-auto border-t border-gray-200 dark:border-gray-700 pt-3">
        <table class="min-w-full text-xs">
            <thead class="text-gray-500">
            <tr>
                <th class="py-1 text-left font-medium">Month</th>
                <th class="py-1 text-right font-medium">Income</th>
                <th class="py-1 text-right font-medium">Needs</th>
                <th class="py-1 text-right font-medium">Wants</th>
                <th class="py-1 text-right font-medium">Savings</th>
            </tr>
            </thead>
            <tbody class="text-gray-700 dark:text-gray-300">
            <template x-for="month in activeMonths" :key="month.index">
                <tr class="border-t border-gray-100 dark:border-gray-700 cursor-pointer hover:bg-gray-50 dark:hover:bg-gray-700/50"
                    @click="anchor = month.index; mode = 'month'">
                    <td class="py-1 whitespace-nowrap text-indigo-600 dark:text-indigo-400" x-text="monthName(month.index)"></td>
                    <td class="py-1 text-right" x-text="format(month.income)"></td>
                    <td class="py-1 text-right" :class="{ 'text-red-500': month.income > 0 && percent(month.needs, month.income) > 50 }"
                        x-text="share(month.needs, month.income)"></td>
                    <td class="py-1 text-right" :class="{ 'text-red-500': month.income > 0 && percent(month.wants, month.income) > 30 }"
                        x-text="share(month.wants, month.income)"></td>
                    <td class="py-1 text-right" :class="{ 'text-red-500': month.income > 0 && percent(month.savings, month.income) < 20 }"
                        x-text="share(month.savings, month.income)"></td>
                </tr>
            </template>
            </tbody>
        </table>
    </div>
</section>

<script>
    function rule503020(months, pageYear, currentMonth, currentYear) {
        // A month is stored as one number (year * 12 + month - 1), so ranges can cross years.
        const data = {};
        Object.entries(months).forEach(([key, row]) => {
            const [y, m] = key.split('-').map(Number);
            data[y * 12 + m - 1] = row;
        });
        const indexes = Object.keys(data).map(Number).sort((a, b) => a - b);
        const isCurrentYear = pageYear === currentYear;
        const min = indexes[0];
        const max = indexes[indexes.length - 1];
        const clamp = i => Math.min(max, Math.max(min, i));
        const start = pageYear * 12 + (isCurrentYear ? currentMonth - 1 : 11);

        return {
            mode: isCurrentYear ? 'month' : 'year',
            anchor: start,
            from: clamp(pageYear * 12),
            to: start,
            modes: [
                { value: 'month', label: 'Month' },
                { value: 'quarter', label: 'Quarter' },
                { value: 'year', label: 'Year' },
                { value: 'last3', label: 'Last 3M' },
                { value: 'last6', label: 'Last 6M' },
                { value: 'last12', label: 'Last 12M' },
                { value: 'all', label: 'All time' },
                { value: 'custom', label: 'Custom' },
            ],

            setMode(mode) {
                // Rolling windows end at the page's default month, not wherever you last browsed.
                if (mode.startsWith('last')) this.anchor = start;
                this.anchor = clamp(this.anchor);
                this.mode = mode;
            },

            rangeFor(anchor) {
                switch (this.mode) {
                    case 'quarter': return [anchor - anchor % 3, anchor - anchor % 3 + 2];
                    case 'year':    return [anchor - anchor % 12, anchor - anchor % 12 + 11];
                    case 'last3':   return [anchor - 2, anchor];
                    case 'last6':   return [anchor - 5, anchor];
                    case 'last12':  return [anchor - 11, anchor];
                    case 'all':     return [min, max];
                    case 'custom':  return [Math.min(this.from, this.to), Math.max(this.from, this.to)];
                    default:        return [anchor, anchor];
                }
            },

            get step() {
                if (this.mode === 'all' || this.mode === 'custom') return 0;
                return { quarter: 3, year: 12 }[this.mode] ?? 1;
            },

            canMove(direction) {
                const next = this.anchor + direction * this.step;
                if (this.step === 1) return next >= min && next <= max;
                const [first, last] = this.rangeFor(next);
                return last >= min && first <= max;
            },

            move(direction) {
                if (this.canMove(direction)) this.anchor += direction * this.step;
            },

            // Months in the selected range that have any activity.
            get activeMonths() {
                const [first, last] = this.rangeFor(this.anchor);
                return indexes
                    .filter(i => i >= first && i <= last)
                    .map(i => ({ index: i, ...data[i] }))
                    .filter(m => m.income || m.needs || m.wants || m.savings);
            },

            get totals() {
                return this.activeMonths.reduce((sum, m) => ({
                    income: sum.income + m.income,
                    needs: sum.needs + m.needs,
                    wants: sum.wants + m.wants,
                    savings: sum.savings + m.savings,
                }), { income: 0, needs: 0, wants: 0, savings: 0 });
            },

            // Percentages come from the period's totals, not an average of monthly percentages.
            get rows() {
                const totals = this.totals;
                return [
                    { key: 'needs', label: 'Needs', target: 50, bar: 'bg-blue-500' },
                    { key: 'wants', label: 'Wants', target: 30, bar: 'bg-amber-500' },
                    { key: 'savings', label: 'Savings', target: 20, bar: 'bg-green-500' },
                ].map(row => {
                    const amount = totals[row.key];
                    const pct = totals.income > 0 ? this.percent(amount, totals.income) : null;
                    const bad = pct !== null && (row.key === 'savings' ? pct < row.target : pct > row.target);
                    return { ...row, amount, pct, bad, targetAmount: totals.income * row.target / 100 };
                });
            },

            get label() {
                const [first, last] = this.rangeFor(this.anchor);
                const year = Math.floor(first / 12);
                if (this.mode === 'quarter') return `Q${Math.floor((first % 12) / 3) + 1} ${year}`;
                if (this.mode === 'year') return `${year}`;
                if (first === last) return this.monthName(first);
                return `${this.monthName(first)} – ${this.monthName(last)}`;
            },

            monthName(index) {
                return new Date(Math.floor(index / 12), index % 12, 1)
                    .toLocaleDateString('en-GB', { month: 'short', year: 'numeric' });
            },

            percent(amount, income) {
                return Math.round(amount / income * 1000) / 10;
            },

            share(amount, income) {
                return income > 0 ? `${this.percent(amount, income)}%` : '—';
            },

            format(amount) {
                return Math.round(amount).toLocaleString('en-US');
            },
        };
    }
</script>
