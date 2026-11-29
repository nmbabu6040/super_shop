@php
    $statusTone = match ($return->status) {
        \App\Enums\JournalEntryStatus::Posted => 'success',
        \App\Enums\JournalEntryStatus::Pending => 'warning',
        \App\Enums\JournalEntryStatus::Rejected => 'danger',
    };
    $fieldClasses =
        'w-full rounded-xl border border-line bg-surface-raised px-3 py-2 text-sm text-ink outline-none transition focus:border-brand-500 focus:ring-4 focus:ring-brand-500/20';
@endphp
<x-layouts.admin :title="$return->return_number" :breadcrumbs="[
    [__('admin.menu.dashboard'), route('admin.dashboard')],
    [__('returns.title'), route('admin.purchase-returns.index')],
    [$return->return_number, null],
]">
    <x-admin.page-header :title="$return->return_number" :subtitle="$return->supplier->name">
        <x-admin.badge :tone="$statusTone">{{ $return->status->label() }}</x-admin.badge>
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
                <dt class="text-ink-muted">{{ __('returns.fields.return_date') }}</dt>
                <dd class="font-medium">{{ $return->return_date->translatedFormat('d M Y') }}</dd>
            </div>
            <div>
                <dt class="text-ink-muted">{{ __('returns.fields.receipt') }}</dt>
                <dd>
                    @can('view', $return->goodsReceipt)
                        <a class="font-medium text-brand-700 hover:underline dark:text-brand-300"
                            href="{{ route('admin.goods-receipts.show', $return->goodsReceipt) }}">{{ $return->goodsReceipt->grn_number }}</a>
                    @else
                        <span class="font-medium">{{ $return->goodsReceipt->grn_number }}</span>
                    @endcan
                </dd>
            </div>
            <div>
                <dt class="text-ink-muted">{{ __('purchasing.fields.warehouse') }}</dt>
                <dd class="font-medium">{{ $return->warehouse->name }}</dd>
            </div>
            <div>
                <dt class="text-ink-muted">{{ __('returns.fields.creator') }}</dt>
                <dd class="font-medium">{{ $return->creator?->name ?? '—' }}</dd>
            </div>
            <div class="sm:col-span-2">
                <dt class="text-ink-muted">{{ __('returns.fields.reason') }}</dt>
                <dd class="font-medium">{{ $return->reason }}</dd>
            </div>
            <div>
                <dt class="text-ink-muted">{{ __('returns.fields.reviewer') }}</dt>
                <dd class="font-medium">
                    {{ $return->reviewer ? $return->reviewer->name . ' · ' . $return->reviewed_at?->translatedFormat('d M Y H:i') : '—' }}
                </dd>
            </div>
            @if ($return->journalEntry)
                <div>
                    <dt class="text-ink-muted">{{ __('inventory.fields.journal') }}</dt>
                    <dd>
                        @can('view', $return->journalEntry)
                            <a class="font-medium text-brand-700 hover:underline dark:text-brand-300"
                                href="{{ route('admin.journal-entries.show', $return->journalEntry) }}">{{ $return->journalEntry->entry_number }}</a>
                        @else
                            <span class="font-medium">{{ $return->journalEntry->entry_number }}</span>
                        @endcan
                    </dd>
                </div>
            @endif
            @if ($return->notes)
                <div class="sm:col-span-2">
                    <dt class="text-ink-muted">{{ __('returns.fields.notes') }}</dt>
                    <dd class="font-medium">{{ $return->notes }}</dd>
                </div>
            @endif
            @if ($return->rejection_reason)
                <div class="sm:col-span-2">
                    <dt class="text-ink-muted">{{ __('journal.rejection_reason') }}</dt>
                    <dd class="font-medium">{{ $return->rejection_reason }}</dd>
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
                    <th class="px-4 py-3 text-start">{{ __('returns.fields.batch') }}</th>
                    <th class="px-4 py-3 text-end">{{ __('purchasing.fields.quantity') }}</th>
                    <th class="px-4 py-3 text-end">{{ __('returns.fields.credit_before_vat') }}</th>
                    <th class="px-4 py-3 text-end">{{ __('purchasing.fields.tax') }}</th>
                    <th class="px-4 py-3 text-end">{{ __('purchasing.fields.line_total') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($return->lines as $line)
                    <tr class="border-t border-line">
                        <td class="px-4 py-3">{{ $line->line_number }}</td>
                        <td class="px-4 py-3">
                            {{ $line->variant->product->name }}@if ($line->variant->options)
                                — {{ implode(' / ', $line->variant->options) }}
                            @endif
                            <div class="font-mono text-xs text-ink-muted">{{ $line->variant->sku }}</div>
                        </td>
                        <td class="px-4 py-3">{{ $line->batch?->batch_number ?? '—' }}</td>
                        <td class="px-4 py-3 text-end">{{ $line->quantity }}</td>
                        <td class="px-4 py-3 text-end">
                            {{ \App\Support\Money\MoneyFormatter::format($line->taxable_amount) }}</td>
                        <td class="px-4 py-3 text-end">
                            {{ \App\Support\Money\MoneyFormatter::format($line->tax_amount) }}</td>
                        <td class="px-4 py-3 text-end font-medium">
                            {{ \App\Support\Money\MoneyFormatter::format($line->line_total) }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot class="border-t border-line text-sm">
                <tr>
                    <td colspan="4" class="px-4 py-2 text-end text-ink-muted">
                        {{ __('returns.fields.credit_before_vat') }}</td>
                    <td class="px-4 py-2 text-end">{{ \App\Support\Money\MoneyFormatter::format($return->subtotal) }}
                    </td>
                    <td class="px-4 py-2 text-end">{{ \App\Support\Money\MoneyFormatter::format($return->tax_total) }}
                    </td>
                    <td></td>
                </tr>
                <tr class="font-semibold">
                    <td colspan="6" class="px-4 py-3 text-end">{{ __('returns.fields.total') }}</td>
                    <td class="px-4 py-3 text-end">{{ \App\Support\Money\MoneyFormatter::format($return->total) }}</td>
                </tr>
            </tfoot>
        </table>
    </div>

    @if ($return->status === \App\Enums\JournalEntryStatus::Pending)
        <div class="flex flex-wrap items-start gap-4">
            @can('approve', $return)
                <form method="POST" action="{{ route('admin.purchase-returns.approve', $return) }}"
                    data-confirm="{{ __('returns.confirm_approve') }}"
                    data-confirm-title="{{ __('admin.common.confirm_title') }}"
                    data-confirm-yes="{{ __('admin.common.confirm_yes') }}"
                    data-confirm-no="{{ __('admin.common.confirm_no') }}">
                    @csrf
                    <button type="submit" class="btn btn-primary">{{ __('journal.actions.approve') }}</button>
                </form>
            @endcan
            @can('reject', $return)
                <details class="rounded-xl border border-line bg-surface-raised p-3">
                    <summary class="cursor-pointer text-sm font-semibold text-red-600">{{ __('journal.actions.reject') }}
                    </summary>
                    <form method="POST" action="{{ route('admin.purchase-returns.reject', $return) }}"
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
        </div>
    @endif
</x-layouts.admin>
