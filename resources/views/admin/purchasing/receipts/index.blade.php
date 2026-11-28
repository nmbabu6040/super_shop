<x-layouts.admin :title="__('receipts.title')" :breadcrumbs="[[__('admin.menu.dashboard'), route('admin.dashboard')], [__('receipts.title'), null]]">
    <x-admin.page-header :title="__('receipts.title')" :subtitle="__('receipts.subtitle')" />

    <form method="GET" class="mb-4 flex flex-wrap items-end gap-3">
        <div>
            <label for="search"
                class="mb-1 block text-xs font-medium text-ink-muted">{{ __('admin.common.search') }}</label>
            <input id="search" name="search" type="search" value="{{ $searchTerm }}"
                placeholder="{{ __('receipts.search_placeholder') }}"
                class="rounded-xl border border-line bg-surface-raised px-3 py-2 text-sm">
        </div>
        <div>
            <label for="supplier_id"
                class="mb-1 block text-xs font-medium text-ink-muted">{{ __('purchasing.fields.supplier') }}</label>
            <select id="supplier_id" name="supplier_id"
                class="rounded-xl border border-line bg-surface-raised px-3 py-2 text-sm">
                <option value="0">{{ __('admin.common.all') }}</option>
                @foreach ($suppliers as $supplier)
                    <option value="{{ $supplier->id }}" @selected($supplierFilter === $supplier->id)>{{ $supplier->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="warehouse_id"
                class="mb-1 block text-xs font-medium text-ink-muted">{{ __('purchasing.fields.warehouse') }}</label>
            <select id="warehouse_id" name="warehouse_id"
                class="rounded-xl border border-line bg-surface-raised px-3 py-2 text-sm">
                <option value="0">{{ __('admin.common.all') }}</option>
                @foreach ($warehouses as $warehouse)
                    <option value="{{ $warehouse->id }}" @selected($warehouseFilter === $warehouse->id)>{{ $warehouse->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="from"
                class="mb-1 block text-xs font-medium text-ink-muted">{{ __('journal.ledger.from') }}</label>
            <input id="from" name="from" type="date" value="{{ $fromDate }}"
                class="rounded-xl border border-line bg-surface-raised px-3 py-2 text-sm">
        </div>
        <div>
            <label for="to"
                class="mb-1 block text-xs font-medium text-ink-muted">{{ __('journal.ledger.to') }}</label>
            <input id="to" name="to" type="date" value="{{ $toDate }}"
                class="rounded-xl border border-line bg-surface-raised px-3 py-2 text-sm">
        </div>
        <button type="submit" class="btn btn-primary">
            <x-ui.icon name="search" class="size-4" />
            {{ __('admin.common.filter') }}
        </button>
        <a href="{{ route('admin.goods-receipts.index') }}" class="btn btn-ghost">{{ __('admin.common.reset') }}</a>
    </form>

    <div class="overflow-x-auto rounded-card border border-line bg-surface-raised shadow-card">
        <table class="min-w-full text-sm">
            <thead class="bg-surface text-xs uppercase tracking-wide text-ink-muted">
                <tr>
                    <th class="px-4 py-3 text-start">{{ __('receipts.fields.number') }}</th>
                    <th class="px-4 py-3 text-start">{{ __('receipts.fields.receipt_date') }}</th>
                    <th class="px-4 py-3 text-start">{{ __('purchasing.fields.supplier') }}</th>
                    <th class="px-4 py-3 text-start">{{ __('receipts.fields.order') }}</th>
                    <th class="px-4 py-3 text-start">{{ __('receipts.fields.invoice_number') }}</th>
                    <th class="px-4 py-3 text-start">{{ __('purchasing.fields.warehouse') }}</th>
                    <th class="px-4 py-3 text-end">{{ __('purchasing.fields.total') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($receipts as $receipt)
                    <tr class="border-t border-line">
                        <td class="px-4 py-3 font-mono text-xs">
                            <a href="{{ route('admin.goods-receipts.show', $receipt) }}"
                                class="font-semibold text-brand-700 hover:underline dark:text-brand-300">{{ $receipt->grn_number }}</a>
                        </td>
                        <td class="px-4 py-3">{{ $receipt->receipt_date->translatedFormat('d M Y') }}</td>
                        <td class="px-4 py-3">{{ $receipt->supplier->name }}</td>
                        <td class="px-4 py-3 font-mono text-xs">{{ $receipt->purchaseOrder->po_number }}</td>
                        <td class="px-4 py-3">{{ $receipt->supplier_invoice_number ?? '—' }}</td>
                        <td class="px-4 py-3">{{ $receipt->warehouse->name }}</td>
                        <td class="px-4 py-3 text-end">{{ \App\Support\Money\MoneyFormatter::format($receipt->total) }}
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="px-4 py-10 text-center text-ink-muted">
                            {{ __('admin.common.no_results') }}</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $receipts->links() }}</div>
</x-layouts.admin>
