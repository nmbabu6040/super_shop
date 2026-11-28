@php
    $statusTone = match ($order->status) {
        \App\Enums\PurchaseOrderStatus::Received, \App\Enums\PurchaseOrderStatus::Approved => 'success',
        \App\Enums\PurchaseOrderStatus::Pending, \App\Enums\PurchaseOrderStatus::PartiallyReceived => 'warning',
        \App\Enums\PurchaseOrderStatus::Rejected => 'danger',
        default => 'neutral',
    };
    $fieldClasses =
        'w-full rounded-xl border border-line bg-surface-raised px-3 py-2 text-sm text-ink outline-none transition focus:border-brand-500 focus:ring-4 focus:ring-brand-500/20';
@endphp
<x-layouts.admin :title="$order->po_number" :breadcrumbs="[
    [__('admin.menu.dashboard'), route('admin.dashboard')],
    [__('purchasing.orders.title'), route('admin.purchase-orders.index')],
    [$order->po_number, null],
]">
    <x-admin.page-header :title="$order->po_number" :subtitle="$order->supplier->name">
        <x-admin.badge :tone="$statusTone">{{ $order->status->label() }}</x-admin.badge>
    </x-admin.page-header>

    @if ($errors->any())
        <div class="mb-4 rounded-xl border border-red-300 bg-red-50 p-4 text-sm text-red-900" role="alert">
            <ul class="list-disc ps-5">
                @foreach ($errors->all() as $errorMessage)
                    <li>{{ $errorMessage }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <section class="mb-6 rounded-card border border-line bg-surface-raised p-6 shadow-card">
        <dl class="grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
            <div>
                <dt class="text-ink-muted">{{ __('purchasing.fields.order_date') }}</dt>
                <dd class="font-medium">{{ $order->order_date->translatedFormat('d M Y') }}</dd>
            </div>
            <div>
                <dt class="text-ink-muted">{{ __('purchasing.fields.expected_date') }}</dt>
                <dd class="font-medium">{{ $order->expected_date?->translatedFormat('d M Y') ?? '—' }}</dd>
            </div>
            <div>
                <dt class="text-ink-muted">{{ __('purchasing.fields.warehouse') }}</dt>
                <dd class="font-medium">{{ $order->warehouse->name }}</dd>
            </div>
            <div>
                <dt class="text-ink-muted">{{ __('purchasing.fields.creator') }}</dt>
                <dd class="font-medium">{{ $order->creator?->name ?? '—' }}</dd>
            </div>
            <div>
                <dt class="text-ink-muted">{{ __('purchasing.fields.reviewer') }}</dt>
                <dd class="font-medium">
                    {{ $order->reviewer ? $order->reviewer->name . ' · ' . $order->reviewed_at?->translatedFormat('d M Y H:i') : '—' }}
                </dd>
            </div>
            @if ($order->notes)
                <div class="sm:col-span-2">
                    <dt class="text-ink-muted">{{ __('purchasing.fields.notes') }}</dt>
                    <dd class="font-medium">{{ $order->notes }}</dd>
                </div>
            @endif
            @if ($order->rejection_reason)
                <div class="sm:col-span-2">
                    <dt class="text-ink-muted">{{ __('journal.rejection_reason') }}</dt>
                    <dd class="font-medium">{{ $order->rejection_reason }}</dd>
                </div>
            @endif
            @if ($order->cancellation_reason)
                <div class="sm:col-span-2">
                    <dt class="text-ink-muted">{{ __('purchasing.fields.cancellation_reason') }}</dt>
                    <dd class="font-medium">{{ $order->cancellation_reason }} ({{ $order->canceller?->name }})</dd>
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
                    <th class="px-4 py-3 text-end">{{ __('purchasing.fields.quantity') }}</th>
                    <th class="px-4 py-3 text-end">{{ __('purchasing.fields.unit_cost') }}</th>
                    <th class="px-4 py-3 text-end">{{ __('purchasing.fields.discount') }}</th>
                    <th class="px-4 py-3 text-end">{{ __('purchasing.fields.tax') }}</th>
                    <th class="px-4 py-3 text-end">{{ __('purchasing.fields.line_total') }}</th>
                    <th class="px-4 py-3 text-end">{{ __('purchasing.fields.received') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($order->lines as $line)
                    <tr class="border-t border-line">
                        <td class="px-4 py-3">{{ $line->line_number }}</td>
                        <td class="px-4 py-3">
                            {{ $line->variant->product->name }}@if ($line->variant->options)
                                — {{ implode(' / ', $line->variant->options) }}
                            @endif
                            <div class="font-mono text-xs text-ink-muted">{{ $line->variant->sku }}</div>
                        </td>
                        <td class="px-4 py-3 text-end">{{ $line->quantity }}</td>
                        <td class="px-4 py-3 text-end">{{ $line->unit_cost }}</td>
                        <td class="px-4 py-3 text-end">
                            {{ \App\Support\Money\MoneyFormatter::format($line->discount_amount) }}</td>
                        <td class="px-4 py-3 text-end">
                            {{ \App\Support\Money\MoneyFormatter::format($line->tax_amount) }} <span
                                class="text-xs text-ink-muted">({{ $line->tax_rate }}%)</span></td>
                        <td class="px-4 py-3 text-end font-medium">
                            {{ \App\Support\Money\MoneyFormatter::format($line->line_total) }}</td>
                        <td class="px-4 py-3 text-end">{{ $line->received_quantity }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot class="border-t border-line text-sm">
                <tr>
                    <td colspan="6" class="px-4 py-2 text-end text-ink-muted">{{ __('purchasing.fields.subtotal') }}
                    </td>
                    <td class="px-4 py-2 text-end">{{ \App\Support\Money\MoneyFormatter::format($order->subtotal) }}
                    </td>
                    <td></td>
                </tr>
                <tr>
                    <td colspan="6" class="px-4 py-2 text-end text-ink-muted">
                        {{ __('purchasing.fields.discount_total') }}</td>
                    <td class="px-4 py-2 text-end">−
                        {{ \App\Support\Money\MoneyFormatter::format($order->discount_total) }}</td>
                    <td></td>
                </tr>
                <tr>
                    <td colspan="6" class="px-4 py-2 text-end text-ink-muted">
                        {{ __('purchasing.fields.tax_total') }}</td>
                    <td class="px-4 py-2 text-end">{{ \App\Support\Money\MoneyFormatter::format($order->tax_total) }}
                    </td>
                    <td></td>
                </tr>
                <tr class="font-semibold">
                    <td colspan="6" class="px-4 py-3 text-end">{{ __('purchasing.fields.total') }}</td>
                    <td class="px-4 py-3 text-end">{{ \App\Support\Money\MoneyFormatter::format($order->total) }}</td>
                    <td></td>
                </tr>
            </tfoot>
        </table>
    </div>

    <div class="flex flex-wrap items-start gap-4">
        @if ($order->status === \App\Enums\PurchaseOrderStatus::Pending)
            @can('approve', $order)
                <form method="POST" action="{{ route('admin.purchase-orders.approve', $order) }}"
                    data-confirm="{{ __('purchasing.orders.confirm_approve') }}"
                    data-confirm-title="{{ __('admin.common.confirm_title') }}"
                    data-confirm-yes="{{ __('admin.common.confirm_yes') }}"
                    data-confirm-no="{{ __('admin.common.confirm_no') }}">
                    @csrf
                    <button type="submit" class="btn btn-primary">{{ __('journal.actions.approve') }}</button>
                </form>
            @endcan
            @can('reject', $order)
                <details class="rounded-xl border border-line bg-surface-raised p-3">
                    <summary class="cursor-pointer text-sm font-semibold text-red-600">{{ __('journal.actions.reject') }}
                    </summary>
                    <form method="POST" action="{{ route('admin.purchase-orders.reject', $order) }}"
                        class="mt-3 space-y-2">
                        @csrf
                        <label for="reject-reason"
                            class="block text-xs font-medium">{{ __('journal.fields.reason') }}</label>
                        <input id="reject-reason" name="reason" type="text" maxlength="200" required
                            class="{{ $fieldClasses }}">
                        <button type="submit"
                            class="btn btn-ghost text-red-600">{{ __('journal.actions.reject') }}</button>
                    </form>
                </details>
            @endcan
        @endif

        @if ($order->status === \App\Enums\PurchaseOrderStatus::Approved)
            @can('update', $order)
                <details class="rounded-xl border border-line bg-surface-raised p-3">
                    <summary class="cursor-pointer text-sm font-semibold text-amber-700">
                        {{ __('purchasing.orders.cancel_title') }}</summary>
                    <form method="POST" action="{{ route('admin.purchase-orders.cancel', $order) }}"
                        class="mt-3 space-y-2">
                        @csrf
                        <label for="cancel-reason"
                            class="block text-xs font-medium">{{ __('journal.fields.reason') }}</label>
                        <input id="cancel-reason" name="reason" type="text" maxlength="200" required
                            class="{{ $fieldClasses }}">
                        <button type="submit"
                            class="btn btn-ghost text-amber-700">{{ __('purchasing.orders.cancel_title') }}</button>
                    </form>
                </details>
            @endcan
        @endif
    </div>


    @if (in_array(
            $order->status,
            [\App\Enums\PurchaseOrderStatus::Approved, \App\Enums\PurchaseOrderStatus::PartiallyReceived],
            true))
        @can('create', \App\Models\GoodsReceipt::class)
            <div class="mt-6">
                <a href="{{ route('admin.goods-receipts.create', $order) }}" class="btn btn-primary">
                    <x-ui.icon name="package" class="size-4" />
                    {{ __('receipts.create_title') }}
                </a>
            </div>
        @endcan
    @endif

    @if ($order->goodsReceipts->isNotEmpty())
        <section class="mt-6 rounded-card border border-line bg-surface-raised p-6 shadow-card">
            <h2 class="mb-3 text-lg font-semibold">{{ __('receipts.title') }}</h2>
            <ul class="divide-y divide-line text-sm">
                @foreach ($order->goodsReceipts as $goodsReceipt)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <a href="{{ route('admin.goods-receipts.show', $goodsReceipt) }}"
                            class="font-mono text-xs font-semibold text-brand-700 hover:underline dark:text-brand-300">{{ $goodsReceipt->grn_number }}</a>
                        <span>{{ $goodsReceipt->receipt_date->translatedFormat('d M Y') }}</span>
                        <span>{{ $goodsReceipt->supplier_invoice_number ?? '—' }}</span>
                        <span
                            class="font-medium">{{ \App\Support\Money\MoneyFormatter::format($goodsReceipt->total) }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</x-layouts.admin>
