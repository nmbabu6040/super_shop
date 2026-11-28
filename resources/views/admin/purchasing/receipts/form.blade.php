@php
    $fieldClasses =
        'w-full rounded-xl border border-line bg-surface-raised px-3 py-2 text-sm text-ink outline-none transition focus:border-brand-500 focus:ring-4 focus:ring-brand-500/20';
@endphp
<x-layouts.admin :title="__('receipts.create_title')" :breadcrumbs="[
    [__('admin.menu.dashboard'), route('admin.dashboard')],
    [__('purchasing.orders.title'), route('admin.purchase-orders.index')],
    [$order->po_number, route('admin.purchase-orders.show', $order)],
    [__('receipts.create_title'), null],
]">
    <x-admin.page-header :title="__('receipts.create_title')" :subtitle="$order->po_number . ' · ' . $order->supplier->name . ' → ' . $order->warehouse->name" />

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

    <form method="POST" action="{{ route('admin.goods-receipts.store', $order) }}" x-data="{
        busy: false,
        rows: @js($initialRows),
        nextUid: {{ count($initialRows) + 1 }},
        addRow(index) {
            const source = this.rows[index];
            this.rows.splice(index + 1, 0, { ...source, uid: this.nextUid++, quantity: '', batch_number: '', expiry_date: '' });
        },
        removeRow(index) { this.rows.splice(index, 1); },
    }"
        x-on:submit="busy = true" x-on:pageshow.window="busy = false" class="space-y-6" novalidate>
        @csrf

        <section class="rounded-card border border-line bg-surface-raised p-6 shadow-card">
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <x-admin.input name="receipt_date" type="date" :label="__('receipts.fields.receipt_date')" :value="old('receipt_date', $defaultDate)"
                    :required="true" />
                <x-admin.input name="supplier_invoice_number" :label="__('receipts.fields.invoice_number')" :help="__('receipts.invoice_help')" />
                <x-admin.input name="supplier_invoice_date" type="date" :label="__('receipts.fields.invoice_date')" />
                <x-admin.input name="notes" :label="__('receipts.fields.notes')" />
            </div>
        </section>

        <section class="rounded-card border border-line bg-surface-raised p-6 shadow-card">
            <h2 class="mb-1 text-lg font-semibold">{{ __('receipts.fields.lines') }}</h2>
            <p class="mb-4 text-xs text-ink-muted">{{ __('receipts.lines_help') }}</p>

            <div class="space-y-3">
                <template x-for="(row, index) in rows" x-bind:key="row.uid">
                    <div class="space-y-3 rounded-xl border border-line p-3">
                        <input type="hidden" x-bind:name="`lines[${index}][purchase_order_line_id]`"
                            x-bind:value="row.purchase_order_line_id">

                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="font-medium" x-text="row.label"></span>
                            <span class="text-xs text-ink-muted"
                                x-text="`{{ __('receipts.fields.ordered') }}: ${row.ordered} · {{ __('receipts.fields.already_received') }}: ${row.received} · {{ __('receipts.fields.outstanding') }}: ${row.outstanding} ${row.unit}`"></span>
                        </div>

                        <div class="grid gap-3 sm:grid-cols-4">
                            <div>
                                <label
                                    class="mb-1 block text-xs font-medium">{{ __('receipts.fields.receive_now') }}</label>
                                <input type="text" inputmode="decimal" class="{{ $fieldClasses }}"
                                    x-model="row.quantity" x-bind:name="`lines[${index}][quantity]`">
                            </div>
                            <div x-show="row.track_batches" x-cloak>
                                <label class="mb-1 block text-xs font-medium">{{ __('receipts.fields.batch') }}</label>
                                <input type="text" class="{{ $fieldClasses }}" x-model="row.batch_number"
                                    x-bind:name="`lines[${index}][batch_number]`" x-bind:disabled="!row.track_batches">
                            </div>
                            <div x-show="row.track_batches && row.track_expiry" x-cloak>
                                <label
                                    class="mb-1 block text-xs font-medium">{{ __('receipts.fields.expiry') }}</label>
                                <input type="date" class="{{ $fieldClasses }}" x-model="row.expiry_date"
                                    x-bind:name="`lines[${index}][expiry_date]`"
                                    x-bind:disabled="!(row.track_batches && row.track_expiry)">
                            </div>
                            <div class="flex items-end justify-end gap-2">
                                <button type="button" class="btn btn-ghost" x-show="row.track_batches" x-cloak
                                    x-on:click="addRow(index)">
                                    <x-ui.icon name="plus" class="size-4" />
                                    {{ __('receipts.add_batch') }}
                                </button>
                                <button type="button" class="btn btn-ghost text-red-600" x-on:click="removeRow(index)"
                                    aria-label="{{ __('purchasing.orders.remove_line') }}">
                                    <x-ui.icon name="trash" class="size-4" />
                                </button>
                            </div>
                        </div>
                    </div>
                </template>
            </div>
        </section>

        <div class="flex items-center gap-3">
            <button type="submit" class="btn btn-primary"
                x-bind:disabled="busy">{{ __('receipts.submit') }}</button>
            <a href="{{ route('admin.purchase-orders.show', $order) }}"
                class="btn btn-ghost">{{ __('admin.common.cancel') }}</a>
        </div>
    </form>
</x-layouts.admin>
