@php
    $fieldClasses =
        'w-full rounded-xl border border-line bg-surface-raised px-3 py-2 text-sm text-ink outline-none transition focus:border-brand-500 focus:ring-4 focus:ring-brand-500/20';
    $oldLines = collect(old('lines', []))->keyBy(fn(array $line): int => (int) ($line['goods_receipt_line_id'] ?? 0));
    $hasReturnable = $rows->contains(fn(array $row): bool => bccomp($row['remaining'], '0', 4) === 1);
@endphp
<x-layouts.admin :title="__('returns.create_title')" :breadcrumbs="[
    [__('admin.menu.dashboard'), route('admin.dashboard')],
    [__('returns.title'), route('admin.purchase-returns.index')],
    [__('returns.create_title'), null],
]">
    <x-admin.page-header :title="__('returns.create_title')" :subtitle="$receipt->grn_number . ' · ' . $receipt->supplier->name . ' → ' . $receipt->warehouse->name" />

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

    @if (!$hasReturnable)
        <p class="rounded-card border border-line bg-surface-raised p-10 text-center text-ink-muted shadow-card">
            {{ __('returns.nothing_returnable') }}</p>
    @else
        <form method="POST" action="{{ route('admin.purchase-returns.store', $receipt) }}" x-data="{ busy: false }"
            x-on:submit="busy = true" x-on:pageshow.window="busy = false" class="space-y-6" novalidate>
            @csrf

            <section class="rounded-card border border-line bg-surface-raised p-6 shadow-card">
                <div class="grid gap-4 sm:grid-cols-3">
                    <x-admin.input name="return_date" type="date" :label="__('returns.fields.return_date')" :value="old('return_date', $defaultDate)"
                        :required="true" />
                    <div class="sm:col-span-2">
                        <x-admin.input name="reason" :label="__('returns.fields.reason')" :required="true" :help="__('returns.reason_help')" />
                    </div>
                    <div class="sm:col-span-3">
                        <x-admin.input name="notes" :label="__('returns.fields.notes')" />
                    </div>
                </div>
            </section>

            <section class="rounded-card border border-line bg-surface-raised p-6 shadow-card">
                <h2 class="mb-1 text-lg font-semibold">{{ __('returns.fields.lines') }}</h2>
                <p class="mb-4 text-xs text-ink-muted">{{ __('returns.lines_help') }}</p>

                <div class="overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead class="text-xs uppercase tracking-wide text-ink-muted">
                            <tr>
                                <th class="px-3 py-2 text-start">{{ __('purchasing.fields.product') }}</th>
                                <th class="px-3 py-2 text-start">{{ __('returns.fields.batch') }}</th>
                                <th class="px-3 py-2 text-end">{{ __('returns.fields.received') }}</th>
                                <th class="px-3 py-2 text-end">{{ __('returns.fields.already_returned') }}</th>
                                <th class="px-3 py-2 text-end">{{ __('returns.fields.can_return') }}</th>
                                <th class="px-3 py-2 text-start">{{ __('returns.fields.return_now') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $index => $row)
                                @php($line = $row['line'])
                                <tr class="border-t border-line">
                                    <td class="px-3 py-2">
                                        {{ $line->variant->product->name }}@if ($line->variant->options)
                                            — {{ implode(' / ', $line->variant->options) }}
                                        @endif
                                        <div class="font-mono text-xs text-ink-muted">{{ $line->variant->sku }}</div>
                                    </td>
                                    <td class="px-3 py-2">{{ $line->batch?->batch_number ?? '—' }}</td>
                                    <td class="px-3 py-2 text-end">{{ $line->quantity }}
                                        {{ $line->variant->product->unit?->symbol }}</td>
                                    <td class="px-3 py-2 text-end">{{ $row['returned'] }}</td>
                                    <td class="px-3 py-2 text-end font-medium">{{ $row['remaining'] }}</td>
                                    <td class="px-3 py-2">
                                        @if (bccomp($row['remaining'], '0', 4) === 1)
                                            <input type="hidden"
                                                name="lines[{{ $index }}][goods_receipt_line_id]"
                                                value="{{ $line->id }}">
                                            <input type="text" inputmode="decimal"
                                                name="lines[{{ $index }}][quantity]"
                                                value="{{ $oldLines->get($line->id)['quantity'] ?? '' }}"
                                                class="w-32 rounded-xl border border-line bg-surface-raised px-2 py-1.5 text-sm">
                                        @else
                                            <span class="text-xs text-ink-muted">—</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>

            <div class="flex items-center gap-3">
                <button type="submit" class="btn btn-primary"
                    x-bind:disabled="busy">{{ __('returns.submit') }}</button>
                <a href="{{ route('admin.goods-receipts.show', $receipt) }}"
                    class="btn btn-ghost">{{ __('admin.common.cancel') }}</a>
            </div>
        </form>
    @endif
</x-layouts.admin>
