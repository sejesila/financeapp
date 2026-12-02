<x-app-layout>
    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white overflow-hidden shadow-xl sm:rounded-lg">
                <div class="p-6">
                    @if ($errors->any())
                        <div class="mb-4 bg-red-50 border-l-4 border-red-400 p-4">
                            <div class="flex">
                                <div class="flex-shrink-0">
                                    <svg class="h-5 w-5 text-red-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                    </svg>
                                </div>
                                <div class="ml-3">
                                    <h3 class="text-sm font-medium text-red-800">Validation Errors</h3>
                                    <div class="mt-2 text-sm text-red-700">
                                        <ul class="list-disc pl-5 space-y-1">
                                            @foreach ($errors->all() as $error)
                                                <li>{{ $error }}</li>
                                            @endforeach
                                        </ul>
                                    </div>
                                </div>
                            </div>
                        </div>
                    @endif

                    @if (session('error'))
                        <div class="mb-4 bg-red-50 border-l-4 border-red-400 p-4">
                            <div class="flex">
                                <div class="flex-shrink-0">
                                    <svg class="h-5 w-5 text-red-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                    </svg>
                                </div>
                                <div class="ml-3">
                                    <p class="text-sm text-red-700">{{ session('error') }}</p>
                                </div>
                            </div>
                        </div>
                    @endif

                    <div class="flex items-center justify-between mb-6">
                        <h2 class="text-2xl font-semibold text-gray-800">Record New Loan</h2>
                        <a href="{{ route('loans-given.index') }}" class="inline-flex items-center px-4 py-2 bg-gray-800 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-gray-700 focus:bg-gray-700 active:bg-gray-900 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 transition ease-in-out duration-150">
                            <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path>
                            </svg>
                            Back
                        </a>
                    </div>

                    <form method="POST" action="{{ route('loans-given.store') }}" class="space-y-6">
                        @csrf

                        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                            {{-- Borrower information --}}
                            <div>
                                <label for="borrower_name" class="block text-sm font-medium text-gray-700">Borrower Name <span class="text-red-600">*</span></label>
                                <input type="text" id="borrower_name" name="borrower_name" value="{{ old('borrower_name') }}"
                                       class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-300 focus:ring focus:ring-indigo-200 focus:ring-opacity-50 @error('borrower_name') border-red-500 @enderror" required>
                                @error('borrower_name')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                                @enderror
                            </div>

                            {{-- Loan details --}}
                            <div>
                                <label for="account_id" class="block text-sm font-medium text-gray-700">Account <span class="text-red-600">*</span></label>
                                <select id="account_id" name="account_id"
                                        class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-300 focus:ring focus:ring-indigo-200 focus:ring-opacity-50 @error('account_id') border-red-500 @enderror" required>
                                    <option value="">Select Account</option>
                                    @foreach ($accounts as $account)
                                        <option value="{{ $account->id }}"
                                                data-balance="{{ $account->current_balance }}"
                                                data-fee-required="{{ $feeRequiredAccountIds->contains($account->id) ? '1' : '0' }}"
                                            {{ old('account_id') == $account->id ? 'selected' : '' }}>
                                            {{ $account->name }} ({{ number_format($account->current_balance, 0) }})
                                        </option>
                                    @endforeach
                                </select>

                                @if ($accounts->isEmpty())
                                    <p class="mt-1 text-xs text-amber-600 font-medium">
                                        No account has more than 100 available, so a loan can't be disbursed right now.
                                    </p>
                                @endif

                                {{-- Funds are deducted from this account on disbursement.
                                     Empty by default; JS fills it only with an insufficient-balance warning. --}}
                                <p class="mt-1 text-xs text-red-600 font-medium" id="account_balance_hint"></p>
                                @error('account_id')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                                @enderror
                            </div>

                            <div>
                                <label for="principal_amount" class="block text-sm font-medium text-gray-700">Principal Amount (KES) <span class="text-red-600">*</span></label>
                                <input type="number" step="0.01" min="1" id="principal_amount" name="principal_amount" value="{{ old('principal_amount') }}"
                                       class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-300 focus:ring focus:ring-indigo-200 focus:ring-opacity-50 @error('principal_amount') border-red-500 @enderror" required>
                                {{-- This is exactly what the borrower owes back — keep it clean of any sending fees. --}}
                                @error('principal_amount')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                                @enderror
                            </div>

                            {{-- Transaction cost — required + auto-filled for M-Pesa / Phides', optional otherwise --}}
                            <div>
                                <label for="transaction_cost" class="block text-sm font-medium text-gray-700">
                                    Transaction Cost (KES)
                                    <span id="fee_required_star" class="text-red-600" style="display: none;">*</span>
                                    <span id="fee_optional_tag" class="text-gray-400 font-normal">(optional)</span>
                                </label>
                                <input type="number" step="0.01" min="0" id="transaction_cost" name="transaction_cost"
                                       value="{{ old('transaction_cost') }}"
                                       class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-300 focus:ring focus:ring-indigo-200 focus:ring-opacity-50 @error('transaction_cost') border-red-500 @enderror">
                                {{-- M-Pesa / Phides' accounts: required, auto-filled from the send money rates based on the
                                     principal. You can still overwrite it (0 included); clearing it refills the automatic value.
                                     Bank / cash accounts: optional, blank means no fee. Recorded as its own expense and never
                                     added to what the borrower owes. --}}
                                @error('transaction_cost')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                                @enderror
                            </div>

                            {{-- Referrer --}}
                            <div>
                                <label for="referrer_id" class="block text-sm font-medium text-gray-700">Referred By</label>
                                <select id="referrer_id" name="referrer_id"
                                        class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-300 focus:ring focus:ring-indigo-200 focus:ring-opacity-50 @error('referrer_id') border-red-500 @enderror">
                                    <option value="">Direct (no referrer)</option>
                                    @foreach ($referrers as $referrer)
                                        <option value="{{ $referrer->id }}"
                                                data-default-share="{{ $referrer->default_share_percentage }}"
                                            {{ old('referrer_id') == $referrer->id ? 'selected' : '' }}>
                                            {{ $referrer->name }} ({{ $referrer->default_share_percentage }}% default)
                                        </option>
                                    @endforeach
                                </select>
                                @error('referrer_id')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                                @enderror
                            </div>

                            {{-- Referrer share % — only shown when a referrer is picked --}}
                            <div id="referrer_share_wrapper" style="display: none;">
                                <label for="referrer_share_percentage" class="block text-sm font-medium text-gray-700">Referrer's Share (%)</label>
                                <input type="number" step="0.01" min="0" max="100" id="referrer_share_percentage" name="referrer_share_percentage"
                                       value="{{ old('referrer_share_percentage') }}"
                                       class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-300 focus:ring focus:ring-indigo-200 focus:ring-opacity-50 @error('referrer_share_percentage') border-red-500 @enderror">
                                {{-- Defaults to the referrer's usual %, but you can override it for this loan. --}}
                                @error('referrer_share_percentage')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                                @enderror
                            </div>

                            {{-- Dates --}}
                            <div>
                                <label for="disbursed_date" class="block text-sm font-medium text-gray-700">Disbursement Date <span class="text-red-600">*</span></label>
                                <input type="date" id="disbursed_date" name="disbursed_date" value="{{ old('disbursed_date', now()->format('Y-m-d')) }}"
                                       class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-300 focus:ring focus:ring-indigo-200 focus:ring-opacity-50 @error('disbursed_date') border-red-500 @enderror" required>
                                @error('disbursed_date')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                                @enderror
                                {{-- Due date is automatically set to 30 days from this date. --}}
                            </div>
                        </div>

                        {{-- Notes --}}
                        <div>
                            <label for="notes" class="block text-sm font-medium text-gray-700">Notes</label>
                            <textarea id="notes" name="notes" rows="3"
                                      class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-300 focus:ring focus:ring-indigo-200 focus:ring-opacity-50 @error('notes') border-red-500 @enderror">{{ old('notes') }}</textarea>
                            @error('notes')
                            <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="flex items-center space-x-4">
                            <button type="submit" id="submit_btn" @disabled($accounts->isEmpty())
                            class="inline-flex items-center px-4 py-2 bg-indigo-600 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-indigo-700 focus:bg-indigo-700 active:bg-indigo-900 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 transition ease-in-out duration-150 disabled:opacity-50 disabled:cursor-not-allowed disabled:hover:bg-indigo-600">
                                <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                Record Loan
                            </button>
                            <a href="{{ route('loans-given.index') }}" class="inline-flex items-center px-4 py-2 bg-gray-800 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-gray-700 focus:bg-gray-700 active:bg-gray-900 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 transition ease-in-out duration-150">
                                Cancel
                            </a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const accountSelect = document.getElementById('account_id');
            const principalInput = document.getElementById('principal_amount');
            const feeInput = document.getElementById('transaction_cost');
            const feeStar = document.getElementById('fee_required_star');
            const feeOptionalTag = document.getElementById('fee_optional_tag');
            const hint = document.getElementById('account_balance_hint');
            const submitBtn = document.getElementById('submit_btn');

            // Nothing to disburse from: the button is already disabled server-side.
            const noAccounts = @json($accounts->isEmpty());

            // M-Pesa "send money" tiers, passed from TransactionService (single source of truth).
            const tiers = @json($sendMoneyTiers);

            // If the form came back from a validation error with a fee, treat it as user-entered.
            let feeEdited = @json(old('transaction_cost') !== null && old('transaction_cost') !== '');

            function mpesaSendMoneyFee(amount) {
                if (!amount || amount <= 0 || !tiers.length) return 0;
                const tier = tiers.find(t => amount >= t.min && amount <= t.max);
                return tier ? tier.cost : tiers[tiers.length - 1].cost;
            }

            // True for M-Pesa / Phides' accounts (decided server-side by feeIsMandatory()).
            function isFeeRequired() {
                const opt = accountSelect.options[accountSelect.selectedIndex];
                return !!opt && opt.getAttribute('data-fee-required') === '1';
            }

            // Required accounts: field is mandatory. Others: optional.
            function syncFeeRequirement() {
                const required = isFeeRequired();
                feeInput.required = required;
                feeStar.style.display = required ? '' : 'none';
                feeOptionalTag.style.display = required ? 'none' : '';
            }

            function autoFillFee() {
                if (feeEdited) return;

                // Bank / cash: no automatic fee, leave blank (blank = no fee).
                if (!isFeeRequired()) {
                    feeInput.value = '';
                    return;
                }

                const amount = parseFloat(principalInput.value) || 0;
                feeInput.value = mpesaSendMoneyFee(amount);
            }

            function checkBalance() {
                if (noAccounts) {
                    submitBtn.disabled = true;
                    return;
                }

                const opt = accountSelect.options[accountSelect.selectedIndex];
                if (!opt || !opt.value) {
                    hint.textContent = '';
                    submitBtn.disabled = false;   // no account yet; the browser's "required" check handles it
                    return;
                }

                const balance = parseFloat(opt.getAttribute('data-balance')) || 0;
                const amount = parseFloat(principalInput.value) || 0;
                const fee = parseFloat(feeInput.value) || 0;
                const total = amount + fee;

                // Compare in cents so 2000.30 vs 2000.3 style float noise can't flip the result.
                const insufficient = Math.round(total * 100) > Math.round(balance * 100);

                if (insufficient) {
                    const totalLabel = total.toLocaleString('en-US', {maximumFractionDigits: 2});
                    const balanceLabel = balance.toLocaleString('en-US', {maximumFractionDigits: 2});
                    hint.textContent = fee > 0
                        ? `⚠️ Principal + fee (${totalLabel}) exceeds available balance (${balanceLabel}). Can't record.`
                        : `⚠️ Amount (${totalLabel}) exceeds available balance (${balanceLabel}). Can't record.`;
                } else {
                    hint.textContent = '';
                }

                submitBtn.disabled = insufficient;
            }

            accountSelect.addEventListener('change', () => {
                // A different account means a different fee rule, so re-evaluate from scratch.
                feeEdited = false;
                syncFeeRequirement();
                autoFillFee();
                checkBalance();
            });

            principalInput.addEventListener('input', () => {
                autoFillFee();
                checkBalance();
            });

            feeInput.addEventListener('input', () => {
                // Typing any value (including 0) locks it in. Clearing the field
                // does NOT refill it mid-edit, otherwise you can't type over it.
                feeEdited = feeInput.value.trim() !== '';
                checkBalance();
            });

            // Leaving the field empty and moving away re-enables auto-calculation
            // (for M-Pesa / Phides' that refills the tier fee; for others it stays blank).
            feeInput.addEventListener('blur', () => {
                if (feeInput.value.trim() === '') {
                    feeEdited = false;
                    autoFillFee();
                    checkBalance();
                }
            });

            syncFeeRequirement();
            autoFillFee();
            checkBalance();

            // Referrer share toggle
            const referrerSelect = document.getElementById('referrer_id');
            const shareWrapper = document.getElementById('referrer_share_wrapper');
            const shareInput = document.getElementById('referrer_share_percentage');

            function toggleReferrerShare() {
                const opt = referrerSelect.options[referrerSelect.selectedIndex];
                if (opt && opt.value) {
                    shareWrapper.style.display = '';
                    if (!shareInput.value) {
                        shareInput.value = opt.getAttribute('data-default-share') || '';
                    }
                } else {
                    shareWrapper.style.display = 'none';
                    shareInput.value = '';
                }
            }

            referrerSelect.addEventListener('change', toggleReferrerShare);
            toggleReferrerShare(); // run once on load, in case old('referrer_id') is set after a validation error
        });
    </script>
</x-app-layout>
