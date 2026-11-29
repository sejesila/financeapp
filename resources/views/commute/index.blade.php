<x-app-layout>
    {{-- Header --}}
    <x-slot name="header">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h2 class="text-lg sm:text-xl font-semibold text-gray-800 dark:text-gray-200">
                    🚲 Bike Commute
                </h2>
                <p class="text-xs sm:text-sm text-gray-500">
                    Track your rides and when the bike pays for itself
                </p>
            </div>
            <div class="flex flex-col gap-2 sm:flex-row">
                <button type="button" onclick="document.getElementById('expensesModal').showModal()"
                        class="inline-flex w-full sm:w-auto items-center justify-center gap-2
                               rounded-xl border border-indigo-600 px-4 py-2.5 text-sm font-medium text-indigo-600
                               hover:bg-indigo-50 dark:text-indigo-400 dark:hover:bg-gray-700 transition-all duration-200">
                    View Bike Expenses
                </button>
                <a href="{{ route('transactions.create') }}"
                   class="inline-flex w-full sm:w-auto items-center justify-center gap-2
                          rounded-xl bg-indigo-600 px-4 py-2.5 text-sm font-medium text-white
                          hover:bg-indigo-700 shadow-md hover:shadow-lg transition-all duration-200">
                    + Add Bike Expense
                </a>
            </div>
        </div>
    </x-slot>

    @php
        $card  = 'rounded-2xl border border-white/60 bg-white dark:bg-gray-800 dark:border-gray-700 p-4 shadow-lg';
        $label = 'block text-xs font-medium mb-1 text-gray-700 dark:text-gray-300';
        $input = 'w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 text-sm';
        $button = 'rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 shadow-md transition-all';
        $heading = 'text-xs font-semibold uppercase tracking-widest text-gray-500 dark:text-gray-400 mb-3';
    @endphp

    <div class="py-6 sm:py-8 bg-gradient-to-br from-slate-50 via-blue-50 to-indigo-50 dark:from-gray-900 dark:via-gray-800 dark:to-gray-900 min-h-screen">
        <div class="mx-auto max-w-7xl px-3 sm:px-6 space-y-6">

            {{-- Flash Messages --}}
            @if (session('success'))
                <div class="rounded-xl bg-green-100 px-4 py-3 text-green-700 text-sm shadow-sm">
                    {{ session('success') }}
                </div>
            @endif
            @if ($errors->any())
                <div class="rounded-xl bg-red-100 px-4 py-3 text-red-700 text-sm shadow-sm">
                    {{ $errors->first() }}
                </div>
            @endif

            {{-- Break-even stats --}}
            <div>
                <p class="{{ $heading }}">Break-even Summary</p>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <div class="rounded-2xl shadow-lg p-4 text-white bg-gradient-to-br from-amber-500 to-orange-600">
                        <p class="text-xs font-semibold uppercase tracking-wider opacity-80 mb-2">Spent on Cycling</p>
                        <p class="text-2xl font-bold tabular-nums">{{ number_format($stats['spent']) }}</p>
                        <p class="text-xs opacity-60 mt-1">KES</p>
                    </div>
                    <div class="rounded-2xl shadow-lg p-4 text-white bg-gradient-to-br from-indigo-500 to-blue-600">
                        <p class="text-xs font-semibold uppercase tracking-wider opacity-80 mb-2">Fare Avoided</p>
                        <p class="text-2xl font-bold tabular-nums">{{ number_format($stats['saved']) }}</p>
                        <p class="text-xs opacity-60 mt-1">KES</p>
                    </div>
                    <div class="rounded-2xl shadow-lg p-4 text-white bg-gradient-to-br from-violet-500 to-purple-700">
                        <p class="text-xs font-semibold uppercase tracking-wider opacity-80 mb-2">
                            {{ $stats['broke_even'] ? 'Ahead By' : 'Still to Recover' }}
                        </p>
                        <p class="text-2xl font-bold tabular-nums">
                            {{ number_format($stats['broke_even'] ? $stats['profit'] : $stats['remaining']) }}
                        </p>
                        <p class="text-xs opacity-60 mt-1">KES</p>
                    </div>
                </div>
            </div>

            {{-- Progress --}}
            <div class="{{ $card }} space-y-3 text-sm text-gray-700 dark:text-gray-300">
                @if ($stats['spent'] <= 0)
                    <p>Record the bike and accessories as an expense under
                        <strong>{{ $setting->category->name }}</strong> to start the break-even count.</p>
                @else
                    <div class="flex justify-between items-center">
                        <span class="font-semibold">Progress</span>
                        <span class="font-bold text-indigo-600 dark:text-indigo-400">{{ $stats['progress'] }}%</span>
                    </div>
                    <div class="h-3 w-full overflow-hidden rounded-full bg-gray-200 dark:bg-gray-700"
                         role="progressbar" aria-valuenow="{{ $stats['progress'] }}" aria-valuemin="0" aria-valuemax="100">
                        <div class="h-3 rounded-full bg-indigo-600" style="width: {{ $stats['progress'] }}%"></div>
                    </div>

                    @if (! $stats['broke_even'])
                        <p><strong>KES {{ number_format($stats['remaining']) }}</strong> left to break even.</p>
                    @elseif ($stats['profit'] > 0)
                        <p>🎉 <strong>KES {{ number_format($stats['profit']) }}</strong> past break even.</p>
                    @else
                        <p>🎉 You have broken even.</p>
                    @endif
                @endif

            </div>

            {{-- Log a ride --}}
            <div class="{{ $card }}">
                <p class="{{ $heading }}">Log a Ride</p>
                <form method="POST" action="{{ route('commute.rides.store') }}"
                      class="grid grid-cols-1 sm:grid-cols-3 gap-4 sm:items-end">
                    @csrf
                    <div>
                        <label for="date" class="{{ $label }}">Date</label>
                        <input id="date" type="date" name="date" class="{{ $input }}"
                               value="{{ old('date', now()->toDateString()) }}" max="{{ now()->toDateString() }}" required>
                    </div>
                    <div>
                        <label for="fare" class="{{ $label }}">Fare Saved (KES)</label>
                        <input id="fare" type="number" name="fare" min="0" step="0.01" class="{{ $input }}"
                               value="{{ old('fare') }}" required>
                    </div>
                    <div>
                        <button type="submit" class="{{ $button }} w-full sm:w-auto">Save Ride</button>
                    </div>
                </form>
            </div>

            {{-- Rides table --}}
            <div class="overflow-x-auto rounded-2xl border border-white/60 bg-white dark:bg-gray-800 dark:border-gray-700 shadow-lg">
                <table class="w-full text-sm">
                    <thead class="bg-gray-50 dark:bg-gray-700/60 text-gray-700 dark:text-gray-300">
                    <tr class="text-xs uppercase tracking-wide">
                        <th class="px-4 py-3 text-left font-semibold">Period</th>
                        <th class="px-4 py-3 text-right font-semibold">Rides</th>
                        <th class="px-4 py-3 text-right font-semibold">Avoided</th>
                        <th class="px-4 py-3 text-center font-semibold">Action</th>
                    </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                    @forelse ($rows as $row)
                        <tr class="hover:bg-blue-50/40 dark:hover:bg-gray-700/50 transition-colors duration-150">
                            <td class="px-4 py-3 text-gray-800 dark:text-gray-200">{{ $row['label'] }}</td>
                            <td class="px-4 py-3 text-right tabular-nums text-gray-700 dark:text-gray-300">{{ $row['count'] }}</td>
                            <td class="px-4 py-3 text-right font-bold tabular-nums text-emerald-600 dark:text-emerald-400">
                                {{ number_format($row['total']) }}
                            </td>
                            <td class="px-4 py-3">
                                <div class="flex flex-wrap justify-center gap-1.5">
                                    @foreach ($row['deletable'] as $ride)
                                        <form method="POST" action="{{ route('commute.rides.destroy', $ride) }}"
                                              onsubmit="return confirm('Remove this ride of KES {{ number_format($ride->fare_saved) }}?')">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit"
                                                    class="inline-flex items-center px-2.5 py-1 rounded-lg text-xs font-medium bg-red-50 text-red-600 hover:bg-red-100 dark:bg-red-900/30 dark:text-red-400 dark:hover:bg-red-900/50 transition-colors">
                                                Delete{{ $row['count'] > 1 ? ' ' . number_format($ride->fare_saved) : '' }}
                                            </button>
                                        </form>
                                    @endforeach
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="px-4 py-16 text-center">
                                <div class="flex flex-col items-center gap-2">
                                    <span class="text-4xl">🚲</span>
                                    <p class="text-gray-500 dark:text-gray-400">No rides yet.</p>
                                </div>
                            </td>
                        </tr>
                    @endforelse
                    </tbody>
                </table>
            </div>

        </div>
    </div>
    {{-- Bike expenses modal --}}
    <dialog id="expensesModal" onclick="if (event.target === this) this.close()"
            class="m-auto w-[calc(100%-2rem)] max-w-2xl rounded-2xl bg-white dark:bg-gray-800 p-0 shadow-xl backdrop:bg-gray-900/50">
        <div class="p-4 sm:p-6">
            <div class="flex items-center justify-between mb-4">
                <h3 class="text-base font-bold text-gray-900 dark:text-white">Bike Expenses</h3>
                <button type="button" onclick="document.getElementById('expensesModal').close()" aria-label="Close"
                        class="text-2xl leading-none text-gray-400 hover:text-gray-600 dark:hover:text-gray-200">&times;</button>
            </div>

            <div class="max-h-[60vh] overflow-y-auto">
                <table class="w-full text-sm">
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                    @forelse ($expenses as $expense)
                        <tr>
                            <td class="py-3 pr-3">
                                <a href="{{ route('transactions.show', $expense) }}"
                                   class="font-medium text-gray-800 dark:text-gray-200 hover:text-indigo-600">
                                    {{ $expense->description }}
                                </a>
                                <div class="text-xs text-gray-400 dark:text-gray-500">
                                    {{ \Carbon\Carbon::parse($expense->date)->format('M d, Y') }}
                                    · {{ $expense->account->name ?? '—' }}
                                </div>
                            </td>
                            <td class="py-3 text-right whitespace-nowrap">
                                <div class="font-bold tabular-nums text-red-600 dark:text-red-400">
                                    {{ number_format($expense->amount) }}
                                </div>
                                @if ($expense->feeTransaction)
                                    <div class="text-xs tabular-nums text-gray-400 dark:text-gray-500">
                                        +{{ number_format($expense->feeTransaction->amount) }} fee
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td class="py-10 text-center text-gray-500 dark:text-gray-400">No bike expenses yet.</td>
                        </tr>
                    @endforelse
                    </tbody>
                </table>
            </div>

            <div class="mt-4 flex justify-between border-t border-gray-200 dark:border-gray-700 pt-4 text-sm font-bold text-gray-900 dark:text-white">
                <span>Total (including fees)</span>
                <span class="tabular-nums">KES {{ number_format($stats['spent']) }}</span>
            </div>
        </div>
    </dialog>
</x-app-layout>
