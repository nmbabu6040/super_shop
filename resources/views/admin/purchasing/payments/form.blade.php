@php
    $fieldClasses =
        'w-full rounded-xl border border-line bg-surface-raised px-3 py-2 text-sm text-ink outline-none transition focus:border-brand-500 focus:ring-4 focus:ring-brand-500/20';
@endphp
<x-layouts.admin :title="__('payments.create_title')" :breadcrumbs="[
    [__('admin.menu.dashboard'), route('admin.dashboard')],
    [__('payments.title'), route('admin.supplier-payments.index')],
    [__('payments.create_title'), null],
]">
    <x-admin.page-header :title="__('payments.create_title')" :subtitle="__('payments.advance_note')" />

    @if ($errors->any())
        <div class="mb-4 rounded-xl border border-red-300 bg-red-50 p-4 text-sm text-red-900 dark:border-red-700 dark:bg-red-900/30 dark:text-red-100"
            role="alert">
            <ul class="list-disc ps-5">
                @foreach ($errors->all() as $errorMessage)
                    <li>{{ $errorMessage }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form method="POST" action="{{ route('admin.supplier-payments.store') }}" x-data="{
        busy: false,
        supplierId: @js((string) old('supplier_id', $preselectedSupplierId ?: '')),
        branchId: @js((string) old('branch_id', $defaultBranchId ?? '')),
        amount: @js((string) old('amount', '')),
        receipts: [],
        baseUrl: @js(route('admin.suppliers.index')),
        async load() {
            this.receipts = [];
            if (!this.supplierId) { return; }
            const query = this.branchId ? '?branch_id=' + this.branchId : '';
            const response = await fetch(this.baseUrl + '/' + this.supplierId + '/outstanding-receipts' + query, { headers: { Accept: 'application/json' } });
            if (response.ok) { this.receipts = (await response.json()).map((receipt) => ({ ...receipt, allocate: '' })); }
        },
        cents(value) { return Math.round(parseFloat(value || 0) * 100) || 0; },
        allocated() { return this.receipts.reduce((sum, receipt) => sum + this.cents(receipt.allocate), 0); },
        advance() { return this.cents(this.amount) - this.allocated(); },
        payFull(receipt) { receipt.allocate = receipt.outstanding; },
        format(cents) { return (cents / 100).toFixed(2); },
    }"
        x-init="load()" x-on:submit="busy = true" x-on:pageshow.window="busy = false" class="space-y-6" novalidate>
        @csrf

        <section class="rounded-card border border-line bg-surface-raised p-6 shadow-card">
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <div>
                    <label for="supplier_id"
                        class="mb-1.5 block text-sm font-medium">{{ __('payments.fields.supplier') }}</label>
                    <select id="supplier_id" name="supplier_id" class="{{ $fieldClasses }}" x-model="supplierId"
                        x-on:change="load()" required>
                        <option value="">{{ __('admin.common.select') }}</option>
                        @foreach ($suppliers as $supplier)
                            <option value="{{ $supplier->id }}">{{ $supplier->name }}</option>
                        @endforeach
                    </select>
                </div>

                @if ($canChooseBranch)
                    <div>
                        <label for="branch_id"
                            class="mb-1.5 block text-sm font-medium">{{ __('payments.fields.branch') }}</label>
                        <select id="branch_id" name="branch_id" class="{{ $fieldClasses }}" x-model="branchId"
                            x-on:change="load()">
                            <option value="">{{ __('journal.head_office') }}</option>
                            @foreach ($branches as $branch)
                                <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                            @endforeach
                        </select>
                        <p class="mt-1 text-xs text-ink-muted">{{ __('payments.branch_help') }}</p>
                    </div>
                @endif

                <x-admin.input name="payment_date" type="date" :label="__('payments.fields.date')" :value="old('payment_date', $defaultDate)"
                    :required="true" />

                <div>
                    <label for="method"
                        class="mb-1.5 block text-sm font-medium">{{ __('payments.fields.method') }}</label>
                    <select id="method" name="method" class="{{ $fieldClasses }}" required>
                        @foreach ($methods as $method)
                            <option value="{{ $method->value }}" @selected(old('method') === $method->value)>{{ $method->label() }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label for="amount"
                        class="mb-1.5 block text-sm font-medium">{{ __('payments.fields.amount') }}</label>
                    <input id="amount" name="amount" type="text" inputmode="decimal" class="{{ $fieldClasses }}"
                        x-model="amount" required>
                </div>

                <x-admin.input name="reference" :label="__('payments.fields.reference')" :help="__('payments.reference_help')" />

                <div class="sm:col-span-2 lg:col-span-3">
                    <x-admin.input name="notes" :label="__('payments.fields.notes')" />
                </div>
            </div>
        </section>

        <section class="rounded-card border border-line bg-surface-raised p-6 shadow-card">
            <h2 class="mb-1 text-lg font-semibold">{{ __('payments.allocate_title') }}</h2>
            <p class="mb-4 text-xs text-ink-muted">{{ __('payments.allocate_help') }}</p>

            <p class="text-sm text-ink-muted" x-show="! supplierId">{{ __('payments.choose_supplier') }}</p>
            <p class="text-sm text-ink-muted" x-show="supplierId && receipts.length === 0">
                {{ __('payments.no_outstanding') }}</p>

            <div class="overflow-x-auto" x-show="receipts.length > 0" x-cloak>
                <table class="min-w-full text-sm">
                    <thead class="text-xs uppercase tracking-wide text-ink-muted">
                        <tr>
                            <th class="px-3 py-2 text-start">{{ __('payments.fields.receipt') }}</th>
                            <th class="px-3 py-2 text-start">{{ __('payments.fields.invoice') }}</th>
                            <th class="px-3 py-2 text-start">{{ __('payments.fields.due_date') }}</th>
                            <th class="px-3 py-2 text-end">{{ __('payments.fields.outstanding') }}</th>
                            <th class="px-3 py-2 text-start">{{ __('payments.fields.allocate_now') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="receipt in receipts" x-bind:key="receipt.id">
                            <tr class="border-t border-line">
                                <td class="px-3 py-2 font-mono text-xs" x-text="receipt.grn_number"></td>
                                <td class="px-3 py-2" x-text="receipt.invoice_number || '—'"></td>
                                <td class="px-3 py-2" x-text="receipt.due_date || '—'"></td>
                                <td class="px-3 py-2 text-end" x-text="receipt.outstanding"></td>
                                <td class="px-3 py-2">
                                    <div class="flex items-center gap-2">
                                        <input type="text" inputmode="decimal"
                                            class="w-32 rounded-xl border border-line bg-surface-raised px-2 py-1.5 text-sm"
                                            x-model="receipt.allocate" x-bind:name="`allocations[${receipt.id}]`">
                                        <button type="button"
                                            class="text-xs font-medium text-brand-700 hover:underline dark:text-brand-300"
                                            x-on:click="payFull(receipt)">{{ __('payments.pay_full') }}</button>
                                    </div>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>

            <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-3">
                <div>
                    <dt class="text-ink-muted">{{ __('payments.fields.allocated') }}</dt>
                    <dd class="font-semibold" x-text="format(allocated())"></dd>
                </div>
                <div>
                    <dt class="text-ink-muted">{{ __('payments.remaining_advance') }}</dt>
                    <dd class="font-semibold" x-bind:class="advance() < 0 ? 'text-red-600' : ''"
                        x-text="format(advance())"></dd>
                </div>
                <div class="flex items-end">
                    <span class="text-xs text-red-600" x-show="advance() < 0"
                        x-cloak>{{ __('payments.errors.allocation_exceeds_payment') }}</span>
                </div>
            </dl>
        </section>

        <div class="flex items-center gap-3">
            <button type="submit" class="btn btn-primary"
                x-bind:disabled="busy">{{ __('payments.submit') }}</button>
            <a href="{{ route('admin.supplier-payments.index') }}"
                class="btn btn-ghost">{{ __('admin.common.cancel') }}</a>
        </div>
    </form>
</x-layouts.admin>
