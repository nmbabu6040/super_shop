@php
    $fieldClasses =
        'w-full rounded-xl border border-line bg-surface-raised px-3 py-2 text-sm text-ink outline-none transition focus:border-brand-500 focus:ring-4 focus:ring-brand-500/20';
@endphp
<x-layouts.admin :title="$payment->payment_number" :breadcrumbs="[
    [__('admin.menu.dashboard'), route('admin.dashboard')],
    [__('payments.title'), route('admin.supplier-payments.index')],
    [$payment->payment_number, null],
]">
    <x-admin.page-header :title="$payment->payment_number" :subtitle="$payment->supplier->name">
        @if ($payment->isVoided())
            <x-admin.badge tone="danger">{{ __('payments.fields.voided') }}</x-admin.badge>
        @endif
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
                <dt class="text-ink-muted">{{ __('payments.fields.date') }}</dt>
                <dd class="font-medium">{{ $payment->payment_date->translatedFormat('d M Y') }}</dd>
            </div>
            <div>
                <dt class="text-ink-muted">{{ __('payments.fields.method') }}</dt>
                <dd class="font-medium">{{ $payment->method->label() }}@if ($payment->reference)
                        · {{ $payment->reference }}
                    @endif
                </dd>
            </div>
            <div>
                <dt class="text-ink-muted">{{ __('payments.fields.branch') }}</dt>
                <dd class="font-medium">{{ $payment->branch?->name ?? __('journal.head_office') }}</dd>
            </div>
            <div>
                <dt class="text-ink-muted">{{ __('payments.fields.creator') }}</dt>
                <dd class="font-medium">{{ $payment->creator?->name ?? '—' }}</dd>
            </div>
            <div>
                <dt class="text-ink-muted">{{ __('payments.fields.amount') }}</dt>
                <dd class="font-medium">{{ \App\Support\Money\MoneyFormatter::format($payment->amount) }}</dd>
            </div>
            <div>
                <dt class="text-ink-muted">{{ __('payments.fields.allocated') }}</dt>
                <dd class="font-medium">{{ \App\Support\Money\MoneyFormatter::format($payment->allocated_amount) }}
                </dd>
            </div>
            <div>
                <dt class="text-ink-muted">{{ __('payments.fields.unallocated') }}</dt>
                <dd class="font-medium">{{ \App\Support\Money\MoneyFormatter::format($payment->unallocatedAmount()) }}
                </dd>
            </div>
            @if ($payment->journalEntry)
                <div>
                    <dt class="text-ink-muted">{{ __('payments.fields.journal') }}</dt>
                    <dd>
                        @can('view', $payment->journalEntry)
                            <a class="font-medium text-brand-700 hover:underline dark:text-brand-300"
                                href="{{ route('admin.journal-entries.show', $payment->journalEntry) }}">{{ $payment->journalEntry->entry_number }}</a>
                        @else
                            <span class="font-medium">{{ $payment->journalEntry->entry_number }}</span>
                        @endcan
                    </dd>
                </div>
            @endif
            @if ($payment->notes)
                <div class="sm:col-span-2">
                    <dt class="text-ink-muted">{{ __('payments.fields.notes') }}</dt>
                    <dd class="font-medium">{{ $payment->notes }}</dd>
                </div>
            @endif
            @if ($payment->isVoided())
                <div class="sm:col-span-2">
                    <dt class="text-ink-muted">{{ __('payments.fields.void_reason') }}</dt>
                    <dd class="font-medium">{{ $payment->void_reason }} ({{ $payment->voider?->name }},
                        {{ $payment->voided_at->translatedFormat('d M Y H:i') }})</dd>
                </div>
            @endif
        </dl>
    </section>

    @if ($payment->allocations->isNotEmpty())
        <div class="mb-6 overflow-x-auto rounded-card border border-line bg-surface-raised shadow-card">
            <table class="min-w-full text-sm">
                <thead class="bg-surface text-xs uppercase tracking-wide text-ink-muted">
                    <tr>
                        <th class="px-4 py-3 text-start">{{ __('payments.fields.receipt') }}</th>
                        <th class="px-4 py-3 text-start">{{ __('payments.fields.invoice') }}</th>
                        <th class="px-4 py-3 text-end">{{ __('payments.fields.total') }}</th>
                        <th class="px-4 py-3 text-end">{{ __('payments.fields.allocated') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($payment->allocations as $allocation)
                        <tr class="border-t border-line">
                            <td class="px-4 py-3 font-mono text-xs">
                                <a href="{{ route('admin.goods-receipts.show', $allocation->goodsReceipt) }}"
                                    class="text-brand-700 hover:underline dark:text-brand-300">{{ $allocation->goodsReceipt->grn_number }}</a>
                            </td>
                            <td class="px-4 py-3">{{ $allocation->goodsReceipt->supplier_invoice_number ?? '—' }}</td>
                            <td class="px-4 py-3 text-end">
                                {{ \App\Support\Money\MoneyFormatter::format($allocation->goodsReceipt->total) }}</td>
                            <td class="px-4 py-3 text-end font-medium">
                                {{ \App\Support\Money\MoneyFormatter::format($allocation->amount) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($canAllocate)
        <section class="mb-6 rounded-card border border-line bg-surface-raised p-6 shadow-card">
            <h2 class="mb-1 text-lg font-semibold">{{ __('payments.allocate_advance_title') }}</h2>
            <p class="mb-4 text-xs text-ink-muted">
                {{ __('payments.allocate_advance_help', ['advance' => \App\Support\Money\MoneyFormatter::format($payment->unallocatedAmount())]) }}
            </p>

            @if ($receipts->isEmpty())
                <p class="text-sm text-ink-muted">{{ __('payments.no_outstanding') }}</p>
            @else
                <form method="POST" action="{{ route('admin.supplier-payments.allocate', $payment) }}"
                    class="space-y-3">
                    @csrf
                    <div class="overflow-x-auto">
                        <table class="min-w-full text-sm">
                            <thead class="text-xs uppercase tracking-wide text-ink-muted">
                                <tr>
                                    <th class="px-3 py-2 text-start">{{ __('payments.fields.receipt') }}</th>
                                    <th class="px-3 py-2 text-start">{{ __('payments.fields.due_date') }}</th>
                                    <th class="px-3 py-2 text-end">{{ __('payments.fields.outstanding') }}</th>
                                    <th class="px-3 py-2 text-start">{{ __('payments.fields.allocate_now') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($receipts as $receipt)
                                    <tr class="border-t border-line">
                                        <td class="px-3 py-2 font-mono text-xs">{{ $receipt['grn_number'] }}</td>
                                        <td class="px-3 py-2">{{ $receipt['due_date'] ?? '—' }}</td>
                                        <td class="px-3 py-2 text-end">{{ $receipt['outstanding'] }}</td>
                                        <td class="px-3 py-2">
                                            <input type="text" inputmode="decimal"
                                                name="allocations[{{ $receipt['id'] }}]"
                                                class="w-32 rounded-xl border border-line bg-surface-raised px-2 py-1.5 text-sm">
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <button type="submit" class="btn btn-primary">{{ __('payments.allocate_submit') }}</button>
                </form>
            @endif
        </section>
    @endif

    @if (!$payment->isVoided())
        @can('void', $payment)
            <details class="rounded-xl border border-line bg-surface-raised p-3">
                <summary class="cursor-pointer text-sm font-semibold text-red-600">{{ __('payments.void_title') }}
                </summary>
                <form method="POST" action="{{ route('admin.supplier-payments.void', $payment) }}" class="mt-3 space-y-2"
                    data-confirm="{{ __('payments.confirm_void') }}"
                    data-confirm-title="{{ __('admin.common.confirm_title') }}"
                    data-confirm-yes="{{ __('admin.common.confirm_yes') }}"
                    data-confirm-no="{{ __('admin.common.confirm_no') }}">
                    @csrf
                    <label for="void-reason" class="block text-xs font-medium">{{ __('journal.fields.reason') }}</label>
                    <input id="void-reason" name="reason" type="text" maxlength="200" required
                        class="{{ $fieldClasses }}">
                    <button type="submit" class="btn btn-ghost text-red-600">{{ __('payments.void_title') }}</button>
                </form>
            </details>
        @endcan
    @endif
</x-layouts.admin>
