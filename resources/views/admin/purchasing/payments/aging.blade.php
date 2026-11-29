<x-layouts.admin :title="__('payments.aging.title')" :breadcrumbs="[[__('admin.menu.dashboard'), route('admin.dashboard')], [__('payments.aging.title'), null]]">
    <x-admin.page-header :title="__('payments.aging.title')" :subtitle="__('payments.aging.subtitle')" />

    <form method="GET" class="mb-4 flex flex-wrap items-end gap-3">
        <div>
            <label for="as_of"
                class="mb-1 block text-xs font-medium text-ink-muted">{{ __('journal.trial.as_of') }}</label>
            <input id="as_of" name="as_of" type="date" value="{{ $asOf }}"
                class="rounded-xl border border-line bg-surface-raised px-3 py-2 text-sm">
        </div>
        <button type="submit" class="btn btn-primary">{{ __('admin.common.filter') }}</button>
    </form>

    <div class="overflow-x-auto rounded-card border border-line bg-surface-raised shadow-card">
        <table class="min-w-full text-sm">
            <thead class="bg-surface text-xs uppercase tracking-wide text-ink-muted">
                <tr>
                    <th class="px-4 py-3 text-start">{{ __('payments.fields.supplier') }}</th>
                    @foreach ($buckets as $bucket)
                        <th class="px-4 py-3 text-end">{{ __('payments.aging.' . $bucket) }}</th>
                    @endforeach
                    <th class="px-4 py-3 text-end">{{ __('payments.fields.total') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($report['rows'] as $row)
                    <tr class="border-t border-line">
                        <td class="px-4 py-3 font-medium">{{ $row['supplier']->name }}</td>
                        @foreach ($buckets as $bucket)
                            <td
                                class="px-4 py-3 text-end {{ $bucket !== 'not_due' && bccomp($row[$bucket], '0', 2) === 1 ? 'text-red-600' : '' }}">
                                {{ bccomp($row[$bucket], '0', 2) === 1 ? \App\Support\Money\MoneyFormatter::format($row[$bucket]) : '—' }}
                            </td>
                        @endforeach
                        <td class="px-4 py-3 text-end font-semibold">
                            {{ \App\Support\Money\MoneyFormatter::format($row['total']) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ count($buckets) + 2 }}" class="px-4 py-10 text-center text-ink-muted">
                            {{ __('payments.aging.none') }}</td>
                    </tr>
                @endforelse
            </tbody>
            <tfoot class="border-t border-line font-semibold">
                <tr>
                    <td class="px-4 py-3">{{ __('journal.totals') }}</td>
                    @foreach ($buckets as $bucket)
                        <td class="px-4 py-3 text-end">
                            {{ \App\Support\Money\MoneyFormatter::format($report['totals'][$bucket]) }}</td>
                    @endforeach
                    <td class="px-4 py-3 text-end">
                        {{ \App\Support\Money\MoneyFormatter::format($report['totals']['total']) }}</td>
                </tr>
            </tfoot>
        </table>
    </div>

    <p class="mt-3 text-xs text-ink-muted">{{ __('payments.aging.note') }}</p>
</x-layouts.admin>
