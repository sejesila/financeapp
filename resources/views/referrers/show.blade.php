<x-app-layout>
    <div class="py-6 sm:py-12">
        <div class="max-w-6xl mx-auto sm:px-6 lg:px-8">
            @if(session('success'))
                <div class="mb-6 bg-green-50 border-l-4 border-green-400 p-4">
                    <p class="text-sm text-green-700">{{ session('success') }}</p>
                </div>
            @endif
            @if(session('error'))
                <div class="mb-6 bg-red-50 border-l-4 border-red-400 p-4">
                    <p class="text-sm text-red-700">{{ session('error') }}</p>
                </div>
            @endif

            <div class="bg-white overflow-hidden shadow-xl sm:rounded-lg mb-6">
                <div class="p-4 sm:p-6">
                    <div class="flex flex-wrap items-center justify-between gap-3 mb-6">
                        <div>
                            <h2 class="text-xl sm:text-2xl font-semibold text-gray-800">{{ $referrer->name }}</h2>
                            <p class="text-sm text-gray-500 mt-1">
                                Default share: {{ number_format($referrer->default_share_percentage, 1) }}%
                                @if(!$referrer->is_active)
                                    <span class="ml-2 inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-gray-100 text-gray-800">Inactive</span>
                                @endif
                            </p>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <a href="{{ route('referrers.statement', $referrer->id) }}"
                               class="inline-flex items-center px-3 sm:px-4 py-2 bg-white border border-gray-300 rounded-md font-semibold text-[11px] sm:text-xs text-gray-700 uppercase tracking-widest hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 transition ease-in-out duration-150">
                                View Statement
                            </a>
                            @if($referrer->floatAccount)
                                <a href="{{ route('referrers.float.index', $referrer->id) }}"
                                   class="inline-flex items-center px-3 sm:px-4 py-2 bg-teal-600 border border-transparent rounded-md font-semibold text-[11px] sm:text-xs text-white uppercase tracking-widest hover:bg-teal-700 focus:bg-teal-700 active:bg-teal-900 focus:outline-none focus:ring-2 focus:ring-teal-500 focus:ring-offset-2 transition ease-in-out duration-150">
                                    Reconcile Float
                                </a>
                            @endif
                            <a href="{{ route('referrer-payouts.create', $referrer->id) }}"
                               class="inline-flex items-center px-3 sm:px-4 py-2 bg-indigo-600 border border-transparent rounded-md font-semibold text-[11px] sm:text-xs text-white uppercase tracking-widest hover:bg-indigo-700 focus:bg-indigo-700 active:bg-indigo-900 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 transition ease-in-out duration-150">
                                Pay Out Referrer
                            </a>
                            <a href="{{ url()->previous() }}"
                               class="inline-flex items-center px-3 sm:px-4 py-2 bg-gray-800 border border-transparent rounded-md font-semibold text-[11px] sm:text-xs text-white uppercase tracking-widest hover:bg-gray-700 focus:bg-gray-700 active:bg-gray-900 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 transition ease-in-out duration-150">
                                Back
                            </a>
                        </div>
                    </div>

                    @php
                        // NOTE: the summary cards below need totals across ALL of the
                        // referrer's loans and payments, so this block still loads the full
                        // set. Only the two tables further down are paginated
                        // ($loansPage / $payoutsPage, passed in from the controller).
                        //
                        // Eager-load payments so the "interest so far" figure on each
                        // active loan below (payments->sum('interest_portion')) doesn't
                        // run an extra query per row.
                        $referredLoans = $referrer->loans()->with('payments')->orderByDesc('disbursed_date')->get();
                        $allPayments   = $referredLoans->flatMap->payments;
                        $unpaidPayments = $allPayments
                            ->whereNull('referrer_payout_id')
                            ->where('referrer_commission_kept', false)
                            ->where('referrer_commission', '>', 0);

                        $outstandingInterest = round((float) $unpaidPayments->sum('interest_portion'), 2);
                        $outstandingPayable  = round((float) $unpaidPayments->sum('referrer_commission'), 2);
                        $retainedTotal       = (float) $allPayments->where('referrer_commission_kept', true)->sum('referrer_commission');
                        $paidOutTotal        = ($referrer->payouts ?? collect())->sum('amount_paid');
                        $floatLimits = $referrer->floatAccount ? $referrer->floatReconcileLimits() : null;

                        // Write-offs charged to her, recovered from her commission at each payout.
                        $recoveriesByLoan    = $referrer->recoveries()->get()->keyBy('loan_given_id');
                        $recoveryOutstanding = $referrer->recoveryOutstanding();
                        $netOwedNow          = max(0, round($outstandingPayable - $recoveryOutstanding, 2));
                    @endphp

                    <div class="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-3 sm:gap-4 mb-6">
                        <div class="bg-gradient-to-br from-purple-50 to-purple-100 rounded-lg border border-purple-200 p-3 sm:p-4">
                            <p class="text-xs sm:text-sm font-medium text-gray-500">Referred Loans</p>
                            <p class="text-base sm:text-lg font-semibold text-gray-900">{{ $referredLoans->count() }}</p>
                        </div>
                        <div class="bg-gradient-to-br from-slate-50 to-slate-100 rounded-lg border border-slate-200 p-3 sm:p-4">
                            <p class="text-xs sm:text-sm font-medium text-gray-500">Interest Not Yet Paid Out</p>
                            <p class="text-base sm:text-lg font-semibold text-gray-900">{{ number_format($outstandingInterest, 0) }}</p>
                        </div>
                        <div class="bg-gradient-to-br from-amber-50 to-amber-100 rounded-lg border border-amber-200 p-3 sm:p-4">
                            <p class="text-xs sm:text-sm font-medium text-gray-500">Owed Now</p>
                            <p class="text-base sm:text-lg font-semibold text-gray-900">{{ number_format($outstandingPayable, 0) }}</p>
                            @if($recoveryOutstanding > 0)
                                <p class="text-[10px] sm:text-xs leading-tight text-gray-500">
                                    {{ number_format($netOwedNow, 0) }} after write-off recovery
                                </p>
                            @endif
                        </div>
                        <div class="bg-gradient-to-br from-blue-50 to-blue-100 rounded-lg border border-blue-200 p-3 sm:p-4">
                            <p class="text-xs sm:text-sm font-medium text-gray-500">Retained Before Deposit</p>
                            <p class="text-base sm:text-lg font-semibold text-gray-900">{{ number_format($retainedTotal, 0) }}</p>
                        </div>
                        <div class="bg-gradient-to-br from-green-50 to-green-100 rounded-lg border border-green-200 p-3 sm:p-4">
                            <p class="text-xs sm:text-sm font-medium text-gray-500">Paid Out (Batches)</p>
                            <p class="text-base sm:text-lg font-semibold text-gray-900">{{ number_format($paidOutTotal, 0) }}</p>
                        </div>
                        @if($recoveryOutstanding > 0)
                            <div class="bg-gradient-to-br from-rose-50 to-rose-100 rounded-lg border border-rose-200 p-3 sm:p-4">
                                <p class="text-xs sm:text-sm font-medium text-gray-500">Write-off Recovery Owed</p>
                                <p class="text-base sm:text-lg font-semibold text-gray-900">{{ number_format($recoveryOutstanding, 0) }}</p>
                                <p class="text-[10px] sm:text-xs leading-tight text-gray-500">
                                    Deducted from her commission at each payout
                                </p>
                            </div>
                        @endif
                        @if($floatLimits)
                            <div class="bg-gradient-to-br from-teal-50 to-teal-100 rounded-lg border border-teal-200 p-3 sm:p-4">
                                <p class="text-xs sm:text-sm font-medium text-gray-500">Reconcilable Now</p>
                                <p class="text-base sm:text-lg font-semibold text-gray-900">{{ number_format($floatLimits['max_total'], 0) }}</p>
                                <p class="text-[10px] sm:text-xs leading-tight text-gray-500">
                                    Float {{ number_format($floatLimits['balance'], 0) }} less her commission {{ number_format($floatLimits['commission'], 0) }}
                                </p>
                            </div>
                        @endif
                    </div>
                </div>
            </div>

            @include('referrers.partials.loan-stats')

            {{-- Effective split of the profit left after costs. Follows the stats period pills. --}}
            @php
                $splitInterest = (float) $loanStats['totalInterest'];
                $splitCosts    = (float) $loanStats['totalTransactionCosts'];
                $splitHerCut   = (float) $loanStats['referrerCost'];   // paid + owed
                $splitMyNet    = (float) $loanStats['netInterest'];

                $splitPool     = $splitInterest - $splitCosts;         // profit after costs, before the split
                $hasSplit      = $splitPool > 0;
                $splitMyPct    = $hasSplit ? round($splitMyNet / $splitPool * 100, 1) : null;
                $splitHerPct   = $hasSplit ? round($splitHerCut / $splitPool * 100, 1) : null;
                $splitGrossPct = $splitInterest > 0 ? round($splitHerCut / $splitInterest * 100, 1) : null;
            @endphp

            <div class="bg-white overflow-hidden shadow-xl sm:rounded-lg mb-6">
                <div class="p-4 sm:p-6">
                    <div class="bg-gradient-to-br from-cyan-50 to-sky-100 rounded-lg border border-cyan-200 p-3 sm:p-4">
                        <p class="text-xs sm:text-sm font-medium text-gray-500">Effective Net Interest Split</p>

                        @if($hasSplit)
                            <p class="text-base sm:text-lg font-semibold text-gray-900">
                                {{ number_format($splitMyPct, 1) }}% you
                                <span class="text-gray-400 font-normal">/</span>
                                {{ number_format($splitHerPct, 1) }}% {{ $referrer->name }}
                            </p>

                            <div class="mt-2 flex h-2 w-full overflow-hidden rounded-full bg-gray-200">
                                <div class="bg-cyan-600" style="width: {{ $splitMyPct }}%"></div>
                                <div class="bg-amber-400" style="width: {{ $splitHerPct }}%"></div>
                            </div>

                            <p class="mt-2 text-[10px] sm:text-xs leading-tight text-gray-500">
                                Interest {{ number_format($splitInterest, 0) }} &minus; costs you bore {{ number_format($splitCosts, 0) }}
                                = {{ number_format($splitPool, 0) }}. You keep {{ number_format($splitMyNet, 0) }},
                                she gets {{ number_format($splitHerCut, 0) }}
                                ({{ number_format($splitGrossPct, 1) }}% of gross interest).
                            </p>
                        @else
                            <p class="text-base sm:text-lg font-semibold text-gray-900">&mdash;</p>
                            <p class="text-[10px] sm:text-xs leading-tight text-gray-500">
                                No profit after costs in this period.
                            </p>
                        @endif
                    </div>
                </div>
            </div>

            <!-- Referred Loans -->
            <div class="bg-white overflow-hidden shadow-xl sm:rounded-lg mb-6">
                <div class="p-4 sm:p-6">
                    <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
                        <h3 class="text-base sm:text-lg font-medium text-gray-900">Referred Loans</h3>

                        <div class="flex items-center gap-2">
                            @foreach(['newest' => 'Newest', 'active_first' => 'Active first', 'paid_first' => 'Paid first'] as $key => $label)
                                <a href="{{ request()->fullUrlWithQuery(['loan_sort' => $key, 'loans_page' => null]) }}"
                                   class="px-3 py-1.5 rounded-full text-xs font-medium border {{ $loanSort === $key ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white text-gray-600 border-gray-300 hover:bg-gray-50' }}">{{ $label }}</a>
                            @endforeach
                        </div>
                    </div>

                    {{-- Empty check uses the full collection, so a page past the end never says "no loans". --}}
                    @if($referredLoans->isEmpty())
                        <div class="bg-blue-50 border-l-4 border-blue-400 p-4">
                            <p class="text-sm text-blue-700">No loans referred by {{ $referrer->name }} yet.</p>
                        </div>
                    @else
                        <div class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200">
                                <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-3 sm:px-6 py-3 text-left text-[10px] sm:text-xs font-medium text-gray-500 uppercase tracking-wider">Borrower</th>
                                    <th class="px-3 sm:px-6 py-3 text-left text-[10px] sm:text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                                    <th class="px-3 sm:px-6 py-3 text-left text-[10px] sm:text-xs font-medium text-gray-500 uppercase tracking-wider">Interest</th>
                                    <th class="px-3 sm:px-6 py-3 text-left text-[10px] sm:text-xs font-medium text-gray-500 uppercase tracking-wider">Referrer Status</th>
                                    <th class="px-3 sm:px-6 py-3 text-left text-[10px] sm:text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                </tr>
                                </thead>
                                <tbody class="bg-white divide-y divide-gray-200">
                                @foreach($loansPage as $loan)
                                    <tr>
                                        <td class="px-3 sm:px-6 py-3 sm:py-4 whitespace-nowrap text-xs sm:text-sm font-medium text-gray-900">{{ $loan->borrower_name }}</td>
                                        <td class="px-3 sm:px-6 py-3 sm:py-4 whitespace-nowrap text-xs sm:text-sm">
                                            @if($loan->status === 'active')
                                                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-green-100 text-green-800">Active</span>
                                            @elseif($loan->status === 'paid')
                                                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-blue-100 text-blue-800">Paid</span>
                                            @else
                                                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-gray-100 text-gray-800">{{ ucfirst(str_replace('_', ' ', $loan->status)) }}</span>
                                            @endif
                                        </td>
                                        <td class="px-3 sm:px-6 py-3 sm:py-4 whitespace-nowrap text-xs sm:text-sm text-gray-500">
                                            @php
                                                // A closed loan's interest_amount is the final, whole-loan
                                                // figure. An active loan has none yet — its only recognized
                                                // interest lives in its rollover payments' interest_portion.
                                                $interestSoFar = $loan->status === 'paid'
                                                    ? $loan->interest_amount
                                                    : $loan->payments->sum('interest_portion');
                                            @endphp
                                            @if($interestSoFar > 0)
                                                {{ number_format($interestSoFar, 0) }}
                                                @if($loan->status !== 'paid')
                                                    <span class="text-xs text-gray-400">(so far)</span>
                                                @endif
                                            @else
                                                -
                                            @endif
                                        </td>
                                        <td class="px-3 sm:px-6 py-3 sm:py-4 whitespace-nowrap text-xs sm:text-sm text-gray-500">
                                            @if($loan->status === 'written_off' && isset($recoveriesByLoan[$loan->id]))
                                                @php $rec = $recoveriesByLoan[$loan->id]; @endphp
                                                <span class="text-rose-600">Charged {{ number_format($rec->amount, 0) }}</span>
                                                <span class="block text-[10px] sm:text-xs text-gray-400">
                                                    {{ $rec->status === 'settled' ? 'fully recovered' : '' . number_format($rec->recovered, 0) . ' recovered' }}
                                                </span>
                                            @elseif($loan->status !== 'paid')
                                                <span class="text-gray-400">Not yet closed</span>
                                            @elseif($loan->referrer_deducted_before_deposit)
                                                <span class="text-blue-600">Retained upfront ({{ number_format($loan->referrer_retained_amount, 0) }})</span>
                                            @elseif($loan->referrer_payout_id)
                                                <span class="text-green-600">Paid out (#{{ $loan->referrer_payout_id }})</span>
                                            @else
                                                <span class="text-amber-600">Owed</span>
                                            @endif
                                        </td>
                                        <td class="px-3 sm:px-6 py-3 sm:py-4 whitespace-nowrap text-xs sm:text-sm">
                                            <a href="{{ route('loans-given.show', $loan->id) }}" class="text-indigo-600 hover:text-indigo-900">View</a>
                                        </td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>

                        <div class="mt-4">
                            {{ $loansPage->links() }}
                        </div>
                    @endif
                </div>
            </div>

            <!-- Write-off Recoveries -->
            @if($recoveriesByLoan->isNotEmpty())
                <div class="bg-white overflow-hidden shadow-xl sm:rounded-lg mb-6">
                    <div class="p-4 sm:p-6">
                        <div class="flex items-center justify-between mb-4">
                            <h3 class="text-base sm:text-lg font-medium text-gray-900">Write-off Recoveries</h3>
                            <span class="text-xs sm:text-sm text-gray-500">
                                <span class="font-medium text-rose-600">{{ number_format($recoveryOutstanding, 0) }}</span> still to recover
                            </span>
                        </div>
                        <p class="text-xs text-gray-500 mb-3">
                            Written-off loans charged to {{ $referrer->name }}. Each payout deducts from her commission,
                            oldest first, until these are covered.
                        </p>
                        <div class="overflow-x-auto border border-gray-200 rounded-lg">
                            <table class="min-w-full divide-y divide-gray-200">
                                <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-3 sm:px-6 py-3 text-left text-[10px] sm:text-xs font-medium text-gray-500 uppercase tracking-wider">Borrower</th>
                                    <th class="px-3 sm:px-6 py-3 text-right text-[10px] sm:text-xs font-medium text-gray-500 uppercase tracking-wider">Charged</th>
                                    <th class="px-3 sm:px-6 py-3 text-right text-[10px] sm:text-xs font-medium text-gray-500 uppercase tracking-wider">Recovered</th>
                                    <th class="px-3 sm:px-6 py-3 text-right text-[10px] sm:text-xs font-medium text-gray-500 uppercase tracking-wider">Outstanding</th>
                                    <th class="px-3 sm:px-6 py-3 text-left text-[10px] sm:text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                                </tr>
                                </thead>
                                <tbody class="bg-white divide-y divide-gray-200">
                                @foreach($recoveriesByLoan as $rec)
                                    @php $recLoan = $referredLoans->firstWhere('id', $rec->loan_given_id); @endphp
                                    <tr>
                                        <td class="px-3 sm:px-6 py-3 sm:py-4 whitespace-nowrap text-xs sm:text-sm font-medium text-gray-900">
                                            @if($recLoan)
                                                <a href="{{ route('loans-given.show', $recLoan->id) }}" class="text-indigo-600 hover:text-indigo-900">{{ $recLoan->borrower_name }}</a>
                                            @else
                                                Loan #{{ $rec->loan_given_id }}
                                            @endif
                                        </td>
                                        <td class="px-3 sm:px-6 py-3 sm:py-4 whitespace-nowrap text-xs sm:text-sm text-gray-500 text-right">{{ number_format($rec->amount, 0) }}</td>
                                        <td class="px-3 sm:px-6 py-3 sm:py-4 whitespace-nowrap text-xs sm:text-sm text-green-600 text-right">{{ number_format($rec->recovered, 0) }}</td>
                                        <td class="px-3 sm:px-6 py-3 sm:py-4 whitespace-nowrap text-xs sm:text-sm font-medium text-right {{ $rec->outstanding > 0 ? 'text-rose-600' : 'text-gray-400' }}">{{ number_format($rec->outstanding, 0) }}</td>
                                        <td class="px-3 sm:px-6 py-3 sm:py-4 whitespace-nowrap text-xs sm:text-sm">
                                            @if($rec->status === 'settled')
                                                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-green-100 text-green-800">Settled</span>
                                            @else
                                                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-rose-100 text-rose-800">Open</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            @endif

            <!-- Payout History -->
            @php
                // Rows to render come from the paginated page; the header totals
                // are computed across ALL of the referrer's payouts.
                $payouts      = $payoutsPage;
                $payoutsCount = $referrer->payouts->count();
                $payoutsTotal = $referrer->payouts->sum('amount_paid');
            @endphp
            <div class="bg-white overflow-hidden shadow-xl sm:rounded-lg">
                <div class="p-4 sm:p-6">
                    <div class="flex items-center justify-between mb-4">
                        <h3 class="text-base sm:text-lg font-medium text-gray-900">Payout History</h3>
                        @if($payoutsCount > 0)
                            <span class="text-xs sm:text-sm text-gray-500">
                                {{ $payoutsCount }} payout{{ $payoutsCount > 1 ? 's' : '' }} ·
                                <span class="font-medium text-green-600">{{ number_format($payoutsTotal, 0) }}</span> total
                            </span>
                        @endif
                    </div>

                    @if($payoutsCount === 0)
                        <div class="bg-blue-50 border-l-4 border-blue-400 p-4">
                            <p class="text-sm text-blue-700">No payout batches recorded yet.</p>
                        </div>
                    @else
                        <p class="text-xs text-gray-500 mb-3">Tap a payout to see the loans it covered.</p>
                        <div class="overflow-x-auto border border-gray-200 rounded-lg">
                            <table class="min-w-full">
                                <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-3 sm:px-6 py-3 text-left text-[10px] sm:text-xs font-medium text-gray-500 uppercase tracking-wider">Payout</th>
                                    <th class="px-3 sm:px-6 py-3 text-left text-[10px] sm:text-xs font-medium text-gray-500 uppercase tracking-wider">Paid Date</th>
                                    <th class="px-3 sm:px-6 py-3 text-left text-[10px] sm:text-xs font-medium text-gray-500 uppercase tracking-wider">Paid From</th>
                                    <th class="px-3 sm:px-6 py-3 text-left text-[10px] sm:text-xs font-medium text-gray-500 uppercase tracking-wider">Period Covered</th>
                                    <th class="px-3 sm:px-6 py-3 text-right text-[10px] sm:text-xs font-medium text-gray-500 uppercase tracking-wider">Loans</th>
                                    <th class="px-3 sm:px-6 py-3 text-right text-[10px] sm:text-xs font-medium text-gray-500 uppercase tracking-wider">Interest</th>
                                    <th class="px-3 sm:px-6 py-3 text-right text-[10px] sm:text-xs font-medium text-gray-500 uppercase tracking-wider">Amount Paid</th>
                                </tr>
                                </thead>

                                @foreach($payouts as $payout)
                                    <tbody x-data="{ open: false }" class="bg-white border-t border-gray-200">
                                    <tr class="cursor-pointer hover:bg-gray-50" @click="open = !open">
                                        <td class="px-3 sm:px-6 py-3 sm:py-4 whitespace-nowrap text-xs sm:text-sm font-medium text-gray-900">
                                            <svg class="inline w-3 h-3 mr-1 text-gray-400 transition-transform" :class="{ 'rotate-90': open }"
                                                 fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/>
                                            </svg>
                                            #{{ $payout->id }}
                                        </td>
                                        <td class="px-3 sm:px-6 py-3 sm:py-4 whitespace-nowrap text-xs sm:text-sm text-gray-500">
                                            {{ \Carbon\Carbon::parse($payout->paid_date)->format('M d, Y') }}
                                        </td>
                                        <td class="px-3 sm:px-6 py-3 sm:py-4 whitespace-nowrap text-xs sm:text-sm text-gray-500">
                                            {{ $payout->account?->name ?? '—' }}
                                            @if($payout->account?->type === 'referrer_float')
                                                <span class="block text-[10px] sm:text-xs text-teal-600">her float</span>
                                            @endif
                                        </td>
                                        <td class="px-3 sm:px-6 py-3 sm:py-4 whitespace-nowrap text-xs sm:text-sm text-gray-500">
                                            {{ \Carbon\Carbon::parse($payout->period_start)->format('M d') }} &ndash; {{ \Carbon\Carbon::parse($payout->period_end)->format('M d, Y') }}
                                        </td>
                                        <td class="px-3 sm:px-6 py-3 sm:py-4 whitespace-nowrap text-xs sm:text-sm text-gray-500 text-right">
                                            {{ $payout->loans->count() }}
                                        </td>
                                        <td class="px-3 sm:px-6 py-3 sm:py-4 whitespace-nowrap text-xs sm:text-sm text-gray-500 text-right">
                                            {{ number_format($payout->total_interest, 0) }}
                                            <span class="block text-[10px] sm:text-xs text-gray-400">{{ number_format($payout->share_percentage, 1) }}% share</span>
                                        </td>
                                        <td class="px-3 sm:px-6 py-3 sm:py-4 whitespace-nowrap text-xs sm:text-sm font-medium text-green-600 text-right">
                                            {{ number_format($payout->amount_paid, 0) }}
                                            @if(($payout->recovery_deducted ?? 0) > 0)
                                                <span class="block text-[10px] sm:text-xs font-normal text-rose-600">
                                                    commission {{ number_format($payout->gross_commission, 0) }}
                                                    &minus; {{ number_format($payout->recovery_deducted, 0) }} write-off
                                                </span>
                                            @endif
                                        </td>
                                    </tr>

                                    <tr x-show="open" x-cloak class="bg-gray-50">
                                        <td colspan="7" class="px-3 sm:px-6 py-3">
                                            @if($payout->loans->isEmpty())
                                                <p class="text-xs text-gray-500">No loans are linked to this payout.</p>
                                            @else
                                                <p class="text-[10px] sm:text-xs font-medium text-gray-500 uppercase tracking-wider mb-2">Loans covered</p>
                                                <div class="space-y-1">
                                                    @foreach($payout->loans->sortBy('repaid_date') as $loan)
                                                        @php
                                                            $sharePct = $loan->referrer_share_percentage ?? $referrer->default_share_percentage;
                                                            $cut = round($loan->interest_amount * ($sharePct / 100), 2);
                                                        @endphp
                                                        <div class="flex items-center justify-between text-xs sm:text-sm">
                                                            <span class="text-gray-700">
                                                                <a href="{{ route('loans-given.show', $loan->id) }}" class="text-indigo-600 hover:text-indigo-900">{{ $loan->borrower_name }}</a>
                                                                <span class="text-gray-400">
                                                                    · {{ number_format($sharePct, 0) }}% of {{ number_format($loan->interest_amount, 0) }}
                                                                    @if($loan->repaid_date) · closed {{ $loan->repaid_date->format('M d') }} @endif
                                                                </span>
                                                            </span>
                                                            <span class="font-medium text-gray-900">{{ number_format($cut, 0) }}</span>
                                                        </div>
                                                    @endforeach
                                                </div>
                                            @endif
                                        </td>
                                    </tr>
                                    </tbody>
                                @endforeach
                            </table>
                        </div>

                        <div class="mt-4">
                            {{ $payoutsPage->links() }}
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
