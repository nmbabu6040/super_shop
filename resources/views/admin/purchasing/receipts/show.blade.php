<x-layouts.admin :title="$receipt->grn_number" :breadcrumbs="[
    [__('admin.menu.dashboard'), route('admin.dashboard')],
    [__('receipts.title'), route('admin.goods-receipts.index')],
    [$receipt->grn_number, null],
]">
    <x-admin.page-header :title="$receipt->grn_number" :subtitle="$receipt->supplier->name" />

    <section class="mb-6 rounded-card border border-line bg-surface-raised p-6 shadow-card">
        <dl class="grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
            <div>
                <dt class="text-ink-muted">{{ __('receipts.fields.receipt_date') }}</dt>
                <dd class="font-medium">{{ $receipt->receipt_date->translatedFormat('d M Y') }}</dd>
            </div>
            <div>
                <dt class="text-ink-muted">{{ __('receipts.fields.order') }}</dt>
                <dd>
                    @can('view', $receipt->purchaseOrder)
                        <a class="font-medium text-brand-700 hover:underline dark:text-brand-300"
                            href="{{ route('admin.purchase-orders.show', $receipt->purchaseOrder) }}">{{ $receipt->purchaseOrder->po_number }}</a>
                    @else
                        <span class="font-medium">{{ $receipt->purchaseOrder->po_number }}</span>
                    @endcan
                </dd>
            </div>
            <div>
                <dt class="text-ink-muted">{{ __('purchasing.fields.warehouse') }}</dt>
                <dd class="font-medium">{{ $receipt->warehouse->name }}</dd>
            </div>
            <div>
                <dt class="text-ink-muted">{{ __('receipts.fields.created_by') }}</dt>
                <dd class="font-medium">{{ $receipt->creator?->name ?? '—' }}</dd>
            </div>
            <div>
                <dt class="text-ink-muted">{{ __('receipts.fields.invoice_number') }}</dt>
                <dd class="font-medium">{{ $receipt->supplier_invoice_number ?? '—' }}@if ($receipt->supplier_invoice_date)
                        · {{ $receipt->supplier_invoice_date->translatedFormat('d M Y') }}
                    @endif
                </dd>
            </div>
            <div>
                <dt class="text-ink-muted">{{ __('receipts.fields.due_date') }}</dt>
                <dd class="font-medium">{{ $receipt->due_date?->translatedFormat('d M Y') ?? '—' }}</dd>
            </div>
            @if ($receipt->journalEntry)
                <div>
                    <dt class="text-ink-muted">{{ __('inventory.fields.journal') }}</dt>
                    <dd>
                        @can('view', $receipt->journalEntry)
                            <a class="font-medium text-brand-700 hover:underline dark:text-brand-300"
                                href="{{ route('admin.journal-entries.show', $receipt->journalEntry) }}">{{ $receipt->journalEntry->entry_number }}</a>
                        @else
                            <span class="font-medium">{{ $receipt->journalEntry->entry_number }}</span>
                        @endcan
                    </dd>
                </div>
            @endif
            @if ($receipt->notes)
                <div class="sm:col-span-2">
                    <dt class="text-ink-muted">{{ __('receipts.fields.notes') }}</dt>
                    <dd class="font-medium">{{ $receipt->notes }}</dd>
                </div>
            @endif
        </dl>
    </section>

    <div class="mb-6 overflow-x-auto rounded-card border border-line bg-surface-raised shadow-card">
        <table class="min-w-full text-sm">
            <thead class="bg-surface text-xs uppercase tracking-wide text-ink-muted">
                <tr>
                    <th class="px-4 py-3 text-start">#</th>
                    <th class="px-4 py-3 text-start">{{ __('purchasing.fields.product') }}</th>
                    <th class="px-4 py-3 text-start">{{ __('receipts.fields.batch') }}</th>
                    <th class="px-4 py-3 text-end">{{ __('purchasing.fields.quantity') }}</th>
                    <th class="px-4 py-3 text-end">{{ __('purchasing.fields.unit_cost') }}</th>
                    <th class="px-4 py-3 text-end">{{ __('purchasing.fields.discount') }}</th>
                    <th class="px-4 py-3 text-end">{{ __('purchasing.fields.tax') }}</th>
                    <th class="px-4 py-3 text-end">{{ __('purchasing.fields.line_total') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($receipt->lines as $line)
                    <tr class="border-t border-line">
                        <td class="px-4 py-3">{{ $line->line_number }}</td>
                        <td class="px-4 py-3">
                            {{ $line->variant->product->name }}@if ($line->variant->options)
                                — {{ implode(' / ', $line->variant->options) }}
                            @endif
                            <div class="font-mono text-xs text-ink-muted">{{ $line->variant->sku }}</div>
                        </td>
                        <td class="px-4 py-3">
                            {{ $line->batch?->batch_number ?? '—' }}
                            @if ($line->batch?->expiry_date)
                                <div class="text-xs text-ink-muted">
                                    {{ $line->batch->expiry_date->translatedFormat('d M Y') }}</div>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-end">{{ $line->quantity }}</td>
                        <td class="px-4 py-3 text-end">{{ $line->unit_cost }}</td>
                        <td class="px-4 py-3 text-end">
                            {{ \App\Support\Money\MoneyFormatter::format($line->discount_amount) }}</td>
                        <td class="px-4 py-3 text-end">
                            {{ \App\Support\Money\MoneyFormatter::format($line->tax_amount) }}</td>
                        <td class="px-4 py-3 text-end font-medium">
                            {{ \App\Support\Money\MoneyFormatter::format($line->line_total) }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot class="border-t border-line text-sm">
                <tr>
                    <td colspan="7" class="px-4 py-2 text-end text-ink-muted">{{ __('purchasing.fields.subtotal') }}
                    </td>
                    <td class="px-4 py-2 text-end">{{ \App\Support\Money\MoneyFormatter::format($receipt->subtotal) }}
                    </td>
                </tr>
                <tr>
                    <td colspan="7" class="px-4 py-2 text-end text-ink-muted">
                        {{ __('purchasing.fields.discount_total') }}</td>
                    <td class="px-4 py-2 text-end">−
                        {{ \App\Support\Money\MoneyFormatter::format($receipt->discount_total) }}</td>
                </tr>
                <tr>
                    <td colspan="7" class="px-4 py-2 text-end text-ink-muted">
                        {{ __('purchasing.fields.tax_total') }}</td>
                    <td class="px-4 py-2 text-end">{{ \App\Support\Money\MoneyFormatter::format($receipt->tax_total) }}
                    </td>
                </tr>
                <tr class="font-semibold">
                    <td colspan="7" class="px-4 py-3 text-end">{{ __('purchasing.fields.total') }}</td>
                    <td class="px-4 py-3 text-end">{{ \App\Support\Money\MoneyFormatter::format($receipt->total) }}
                    </td>
                </tr>
            </tfoot>
        </table>
    </div>


    @can('create', \App\Models\PurchaseReturn::class)
        <div class="mt-6">
            <a href="{{ route('admin.purchase-returns.create', $receipt) }}" class="btn btn-ghost">
                <x-ui.icon name="rotate" class="size-4" />
                {{ __('returns.return_goods') }}
            </a>
        </div>
    @endcan

    @if ($receipt->purchaseReturns->isNotEmpty())
        <section class="mt-6 rounded-card border border-line bg-surface-raised p-6 shadow-card">
            <h2 class="mb-3 text-lg font-semibold">{{ __('returns.title') }}</h2>
            <ul class="divide-y divide-line text-sm">
                @foreach ($receipt->purchaseReturns as $purchaseReturn)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <a href="{{ route('admin.purchase-returns.show', $purchaseReturn) }}"
                            class="font-mono text-xs font-semibold text-brand-700 hover:underline dark:text-brand-300">{{ $purchaseReturn->return_number }}</a>
                        <span>{{ $purchaseReturn->return_date->translatedFormat('d M Y') }}</span>
                        <span>{{ $purchaseReturn->status->label() }}</span>
                        <span
                            class="font-medium">{{ \App\Support\Money\MoneyFormatter::format($purchaseReturn->total) }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</x-layouts.admin>
