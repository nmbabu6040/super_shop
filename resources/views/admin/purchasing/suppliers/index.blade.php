<x-layouts.admin :title="__('purchasing.suppliers.title')" :breadcrumbs="[[__('admin.menu.dashboard'), route('admin.dashboard')], [__('purchasing.suppliers.title'), null]]">
    <x-admin.page-header :title="__('purchasing.suppliers.title')" :subtitle="__('purchasing.suppliers.subtitle')">
        @can('create', \App\Models\Supplier::class)
            <a href="{{ route('admin.suppliers.create') }}" class="btn btn-primary">
                <x-ui.icon name="plus" class="size-4" />
                {{ __('purchasing.suppliers.create_title') }}
            </a>
        @endcan
    </x-admin.page-header>

    <form method="GET" class="mb-4 flex flex-wrap items-end gap-3">
        <div>
            <label for="search"
                class="mb-1 block text-xs font-medium text-ink-muted">{{ __('admin.common.search') }}</label>
            <input id="search" name="search" type="search" value="{{ $searchTerm }}"
                placeholder="{{ __('purchasing.suppliers.search_placeholder') }}"
                class="rounded-xl border border-line bg-surface-raised px-3 py-2 text-sm">
        </div>
        <div>
            <label for="active"
                class="mb-1 block text-xs font-medium text-ink-muted">{{ __('admin.common.status') }}</label>
            <select id="active" name="active"
                class="rounded-xl border border-line bg-surface-raised px-3 py-2 text-sm">
                <option value="">{{ __('admin.common.all') }}</option>
                <option value="1" @selected($activeFilter === '1')>{{ __('admin.common.active') }}</option>
                <option value="0" @selected($activeFilter === '0')>{{ __('admin.common.inactive') }}</option>
            </select>
        </div>
        @if ($canSeeDeleted)
            <label class="flex items-center gap-2 pb-2 text-sm">
                <input type="checkbox" name="trashed" value="1" class="size-4 accent-brand-600"
                    @checked($showDeleted)>
                {{ __('purchasing.suppliers.show_deleted') }}
            </label>
        @endif
        <button type="submit" class="btn btn-primary">
            <x-ui.icon name="search" class="size-4" />
            {{ __('admin.common.filter') }}
        </button>
        <a href="{{ route('admin.suppliers.index') }}" class="btn btn-ghost">{{ __('admin.common.reset') }}</a>
    </form>

    <div class="overflow-x-auto rounded-card border border-line bg-surface-raised shadow-card">
        <table class="min-w-full text-sm">
            <thead class="bg-surface text-xs uppercase tracking-wide text-ink-muted">
                <tr>
                    <th class="px-4 py-3 text-start">{{ __('purchasing.suppliers.fields.code') }}</th>
                    <th class="px-4 py-3 text-start">{{ __('purchasing.suppliers.fields.name') }}</th>
                    <th class="px-4 py-3 text-start">{{ __('purchasing.suppliers.fields.contact_person') }}</th>
                    <th class="px-4 py-3 text-start">{{ __('purchasing.suppliers.fields.phone') }}</th>
                    <th class="px-4 py-3 text-end">{{ __('purchasing.suppliers.fields.payment_terms_days') }}</th>
                    <th class="px-4 py-3 text-start">{{ __('admin.common.status') }}</th>
                    <th class="px-4 py-3 text-end">{{ __('admin.common.actions') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($suppliers as $supplier)
                    <tr class="border-t border-line">
                        <td class="px-4 py-3 font-mono text-xs">{{ $supplier->code }}</td>
                        <td class="px-4 py-3 font-medium">{{ $supplier->name }}</td>
                        <td class="px-4 py-3">{{ $supplier->contact_person ?? '—' }}</td>
                        <td class="px-4 py-3">{{ $supplier->phone ?? '—' }}</td>
                        <td class="px-4 py-3 text-end">{{ $supplier->payment_terms_days }}</td>
                        <td class="px-4 py-3">
                            <x-admin.badge :tone="$supplier->is_active ? 'success' : 'neutral'">
                                {{ $supplier->is_active ? __('admin.common.active') : __('admin.common.inactive') }}
                            </x-admin.badge>
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex items-center justify-end gap-2">
                                @if ($supplier->trashed())
                                    @can('restore', $supplier)
                                        <form method="POST" action="{{ route('admin.suppliers.restore', $supplier) }}">
                                            @csrf
                                            <button type="submit" class="btn btn-ghost">
                                                <x-ui.icon name="rotate" class="size-4" />
                                                {{ __('admin.common.restore') }}
                                            </button>
                                        </form>
                                    @endcan
                                @else
                                    @can('viewLedger', \App\Models\Supplier::class)
                                        <a href="{{ route('admin.suppliers.ledger', $supplier) }}"
                                            class="btn btn-ghost">{{ __('payments.ledger.link') }}</a>
                                    @endcan
                                    @can('update', $supplier)
                                        <a href="{{ route('admin.suppliers.edit', $supplier) }}" class="btn btn-ghost">
                                            <x-ui.icon name="pencil" class="size-4" />
                                            {{ __('admin.common.edit') }}
                                        </a>
                                    @endcan
                                    @can('delete', $supplier)
                                        <form method="POST" action="{{ route('admin.suppliers.destroy', $supplier) }}"
                                            data-confirm="{{ __('purchasing.suppliers.confirm_delete') }}"
                                            data-confirm-title="{{ __('admin.common.confirm_title') }}"
                                            data-confirm-yes="{{ __('admin.common.confirm_yes') }}"
                                            data-confirm-no="{{ __('admin.common.confirm_no') }}">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-ghost text-red-600">
                                                <x-ui.icon name="trash" class="size-4" />
                                                {{ __('admin.common.delete') }}
                                            </button>
                                        </form>
                                    @endcan
                                @endif
                            </div>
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

    <div class="mt-4">{{ $suppliers->links() }}</div>
</x-layouts.admin>
