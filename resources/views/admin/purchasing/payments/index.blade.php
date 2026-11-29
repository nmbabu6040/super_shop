<x-layouts.admin :title="__('payments.title')" :breadcrumbs="[[__('admin.menu.dashboard'), route('admin.dashboard')], [__('payments.title'), null]]">
    <x-admin.page-header :title="__('payments.title')" :subtitle="__('payments.subtitle')">
        @can('create', \App\Models\SupplierPayment::class)
            <a href="{{ route('admin.supplier-payments.create') }}" class="btn btn-primary">
                <x-ui.icon name="plus" class="size-4" />
                {{ __('payments.create_title') }}
            </a>
        @endcan
    </x-admin.page-header>

    <form method="GET" class="mb-4 flex flex-wrap items-end gap-3">
        <div>
            <label for="search"
                class="mb-1 block text-xs font-medium text-ink-muted">{{ __('admin.common.search') }}</label>
            <input id="search" name="search" type="search" value="{{ $searchTerm }}"
                placeholder="{{ __('payments.search_placeholder') }}"
                class="rounded-xl border border-line bg-surface-raised px-3 py-2 text-sm">
        </div>
        <div>
            <label for="supplier_id"
                class="mb-1 block text-xs font-medium text-ink-muted">{{ __('payments.fields.supplier') }}</label>
            <select id="supplier_id" name="supplier_id"
                class="rounded-xl border border-line bg-surface-raised px-3 py-2 text-sm">
                <option value="0">{{ __('admin.common.all') }}</option>
                @foreach ($suppliers as $supplier)
                    <option value="{{ $supplier->id }}" @selected($supplierFilter === $supplier->id)>{{ $supplier->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="method"
                class="mb-1 block text-xs font-medium text-ink-muted">{{ __('payments.fields.method') }}</label>
            <select id="method" name="method"
                class="rounded-xl border border-line bg-surface-raised px-3 py-2 text-sm">
                <option value="">{{ __('admin.common.all') }}</option>
                @foreach ($methods as $method)
                    <option value="{{ $method->value }}" @selected($methodFilter === $method->value)>{{ $method->label() }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="status"
                class="mb-1 block text-xs font-medium text-ink-muted">{{ __('payments.fields.status') }}</label>
            <select id="status" name="status"
                class="rounded-xl border border-line bg-surface-raised px-3 py-2 text-sm">
                <option value="">{{ __('admin.common.all') }}</option>
                <option value="valid" @selected($statusFilter === 'valid')>{{ __('payments.valid') }}</option>
                <option value="voided" @selected($statusFilter === 'voided')>{{ __('payments.fields.voided') }}</option>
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
        <a href="{{ route('admin.supplier-payments.index') }}"
            class="btn btn-ghost">{{ __('admin.common.reset') }}</a>
    </form>

    <div class="overflow-x-auto rounded-card border border-line bg-surface-raised shadow-card">
        <table class="min-w-full text-sm">
            <thead class="bg-surface text-xs uppercase tracking-wide text-ink-muted">
                <tr>
                    <th class="px-4 py-3 text-start">{{ __('payments.fields.number') }}</th>
                    <th class="px-4 py-3 text-start">{{ __('payments.fields.date') }}</th>
                    <th class="px-4 py-3 text-start">{{ __('payments.fields.supplier') }}</th>
                    <th class="px-4 py-3 text-start">{{ __('payments.fields.method') }}</th>
                    <th class="px-4 py-3 text-start">{{ __('payments.fields.branch') }}</th>
                    <th class="px-4 py-3 text-end">{{ __('payments.fields.amount') }}</th>
                    <th class="px-4 py-3 text-start">{{ __('payments.fields.status') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($payments as $payment)
                    <tr class="border-t border-line">
                        <td class="px-4 py-3 font-mono text-xs">
                            <a href="{{ route('admin.supplier-payments.show', $payment) }}"
                                class="font-semibold text-brand-700 hover:underline dark:text-brand-300">{{ $payment->payment_number }}</a>
                        </td>
                        <td class="px-4 py-3">{{ $payment->payment_date->translatedFormat('d M Y') }}</td>
                        <td class="px-4 py-3">{{ $payment->supplier->name }}</td>
                        <td class="px-4 py-3">{{ $payment->method->label() }}</td>
                        <td class="px-4 py-3">{{ $payment->branch?->name ?? __('journal.head_office') }}</td>
                        <td class="px-4 py-3 text-end">
                            {{ \App\Support\Money\MoneyFormatter::format($payment->amount) }}</td>
                        <td class="px-4 py-3">
                            @if ($payment->isVoided())
                                <x-admin.badge tone="danger">{{ __('payments.fields.voided') }}</x-admin.badge>
                            @elseif (bccomp($payment->unallocatedAmount(), '0', 2) === 1)
                                <x-admin.badge tone="warning">{{ __('payments.advance') }}</x-admin.badge>
                            @else
                                <x-admin.badge tone="success">{{ __('payments.valid') }}</x-admin.badge>
                            @endif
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

    <div class="mt-4">{{ $payments->links() }}</div>
</x-layouts.admin>
