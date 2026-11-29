<x-layouts.admin :title="__('returns.title')" :breadcrumbs="[[__('admin.menu.dashboard'), route('admin.dashboard')], [__('returns.title'), null]]">
    <x-admin.page-header :title="__('returns.title')" :subtitle="__('returns.subtitle')" />

    <form method="GET" class="mb-4 flex flex-wrap items-end gap-3">
        <div>
            <label for="search"
                class="mb-1 block text-xs font-medium text-ink-muted">{{ __('admin.common.search') }}</label>
            <input id="search" name="search" type="search" value="{{ $searchTerm }}"
                placeholder="{{ __('returns.search_placeholder') }}"
                class="rounded-xl border border-line bg-surface-raised px-3 py-2 text-sm">
        </div>
        <div>
            <label for="status"
                class="mb-1 block text-xs font-medium text-ink-muted">{{ __('returns.fields.status') }}</label>
            <select id="status" name="status"
                class="rounded-xl border border-line bg-surface-raised px-3 py-2 text-sm">
                <option value="">{{ __('admin.common.all') }}</option>
                @foreach ($statuses as $status)
                    <option value="{{ $status->value }}" @selected($statusFilter === $status->value)>{{ $status->label() }}</option>
                @endforeach
            </select>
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
        <a href="{{ route('admin.purchase-returns.index') }}" class="btn btn-ghost">{{ __('admin.common.reset') }}</a>
    </form>

    <div class="overflow-x-auto rounded-card border border-line bg-surface-raised shadow-card">
        <table class="min-w-full text-sm">
            <thead class="bg-surface text-xs uppercase tracking-wide text-ink-muted">
                <tr>
                    <th class="px-4 py-3 text-start">{{ __('returns.fields.number') }}</th>
                    <th class="px-4 py-3 text-start">{{ __('returns.fields.return_date') }}</th>
                    <th class="px-4 py-3 text-start">{{ __('purchasing.fields.supplier') }}</th>
                    <th class="px-4 py-3 text-start">{{ __('returns.fields.receipt') }}</th>
                    <th class="px-4 py-3 text-end">{{ __('returns.fields.total') }}</th>
                    <th class="px-4 py-3 text-start">{{ __('returns.fields.status') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($returns as $return)
                    <tr class="border-t border-line">
                        <td class="px-4 py-3 font-mono text-xs">
                            <a href="{{ route('admin.purchase-returns.show', $return) }}"
                                class="font-semibold text-brand-700 hover:underline dark:text-brand-300">{{ $return->return_number }}</a>
                        </td>
                        <td class="px-4 py-3">{{ $return->return_date->translatedFormat('d M Y') }}</td>
                        <td class="px-4 py-3">{{ $return->supplier->name }}</td>
                        <td class="px-4 py-3 font-mono text-xs">{{ $return->goodsReceipt->grn_number }}</td>
                        <td class="px-4 py-3 text-end">{{ \App\Support\Money\MoneyFormatter::format($return->total) }}
                        </td>
                        <td class="px-4 py-3">
                            <x-admin.badge :tone="match ($return->status) {
                                \App\Enums\JournalEntryStatus::Posted => 'success',
                                \App\Enums\JournalEntryStatus::Pending => 'warning',
                                \App\Enums\JournalEntryStatus::Rejected => 'danger',
                            }">{{ $return->status->label() }}</x-admin.badge>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="px-4 py-10 text-center text-ink-muted">
                            {{ __('admin.common.no_results') }}</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $returns->links() }}</div>
</x-layouts.admin>
