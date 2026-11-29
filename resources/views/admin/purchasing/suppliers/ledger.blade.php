<x-layouts.admin :title="__('payments.ledger.title') . ' · ' . $supplier->name" :breadcrumbs="[
    [__('admin.menu.dashboard'), route('admin.dashboard')],
    [__('purchasing.suppliers.title'), route('admin.suppliers.index')],
    [__('payments.ledger.title'), null],
]">
    <x-admin.page-header :title="$supplier->name" :subtitle="__('payments.ledger.title') . ' · ' . $supplier->code">
        @can('create', \App\Models\SupplierPayment::class)
            <a href="{{ route('admin.supplier-payments.create', ['supplier_id' => $supplier->id]) }}" class="btn btn-primary">
                <x-ui.icon name="plus" class="size-4" />
                {{ __('payments.ledger.pay_button') }}
            </a>
        @endcan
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

    <section class="mb-6 grid gap-4 sm:grid-cols-3">
        <div class="rounded-card border border-line bg-surface-raised p-4 shadow-card">
            <p class="text-xs text-ink-muted">{{ __('payments.ledger.we_owe') }}</p>
            <p class="text-xl font-semibold {{ bccomp($statement['closing'], '0', 2) === 1 ? 'text-red-600' : '' }}">
                {{ \App\Support\Money\MoneyFormatter::format($statement['closing']) }}</p>
            <p class="text-xs text-ink-muted">{{ __('payments.ledger.owed_note') }}</p>
        </div>
        <div class="rounded-card border border-line bg-surface-raised p-4 shadow-card">
            <p class="text-xs text-ink-muted">{{ __('payments.ledger.advance') }}</p>
            <p class="text-xl font-semibold">{{ \App\Support\Money\MoneyFormatter::format($advance) }}</p>
        </div>
        <div class="rounded-card border border-line bg-surface-raised p-4 shadow-card">
            <p class="text-xs text-ink-muted">{{ __('purchasing.suppliers.fields.payment_terms_days') }}</p>
            <p class="text-xl font-semibold">{{ $supplier->payment_terms_days }}</p>
        </div>
    </section>

    <form method="GET" class="mb-4 flex flex-wrap items-end gap-3">
        <div>
            <label for="from"
                class="mb-1 block text-xs font-medium text-ink-muted">{{ __('journal.ledger.from') }}</label>
            <input id="from" name="from" type="date" value="{{ $from }}"
                class="rounded-xl border border-line bg-surface-raised px-3 py-2 text-sm">
        </div>
        <div>
            <label for="to"
                class="mb-1 block text-xs font-medium text-ink-muted">{{ __('journal.ledger.to') }}</label>
            <input id="to" name="to" type="date" value="{{ $to }}"
                class="rounded-xl border border-line bg-surface-raised px-3 py-2 text-sm">
        </div>
        <button type="submit" class="btn btn-primary">{{ __('admin.common.filter') }}</button>
    </form>

    <div class="overflow-x-auto rounded-card border border-line bg-surface-raised shadow-card">
        <table class="min-w-full text-sm">
            <thead class="bg-surface text-xs uppercase tracking-wide text-ink-muted">
                <tr>
                    <th class="px-4 py-3 text-start">{{ __('payments.fields.date') }}</th>
                    <th class="px-4 py-3 text-start">{{ __('payments.ledger.type') }}</th>
                    <th class="px-4 py-3 text-start">{{ __('journal.fields.description') }}</th>
                    <th class="px-4 py-3 text-end">{{ __('payments.ledger.debit') }}</th>
                    <th class="px-4 py-3 text-end">{{ __('payments.ledger.credit') }}</th>
                    <th class="px-4 py-3 text-end">{{ __('journal.ledger.balance') }}</th>
                </tr>
            </thead>
            <tbody>
                <tr class="border-t border-line bg-surface/60 font-medium">
                    <td colspan="5" class="px-4 py-3">{{ __('journal.ledger.opening') }}</td>
                    <td class="px-4 py-3 text-end">
                        {{ \App\Support\Money\MoneyFormatter::format($statement['opening']) }}</td>
                </tr>
                @foreach ($statement['rows'] as $row)
                    <tr class="border-t border-line">
                        <td class="px-4 py-3">
                            {{ \Carbon\CarbonImmutable::parse($row['date'])->translatedFormat('d M Y') }}</td>
                        <td class="px-4 py-3">{{ __('payments.ledger.types.' . $row['type']) }}</td>
                        <td class="px-4 py-3">{{ $row['description'] }}</td>
                        <td class="px-4 py-3 text-end">
                            {{ bccomp($row['debit'], '0', 2) === 1 ? \App\Support\Money\MoneyFormatter::format($row['debit']) : '' }}
                        </td>
                        <td class="px-4 py-3 text-end">
                            {{ bccomp($row['credit'], '0', 2) === 1 ? \App\Support\Money\MoneyFormatter::format($row['credit']) : '' }}
                        </td>
                        <td class="px-4 py-3 text-end">{{ \App\Support\Money\MoneyFormatter::format($row['balance']) }}
                        </td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot class="border-t border-line font-semibold">
                <tr>
                    <td colspan="3" class="px-4 py-3 text-end">{{ __('journal.ledger.closing') }}</td>
                    <td class="px-4 py-3 text-end">
                        {{ \App\Support\Money\MoneyFormatter::format($statement['total_debit']) }}</td>
                    <td class="px-4 py-3 text-end">
                        {{ \App\Support\Money\MoneyFormatter::format($statement['total_credit']) }}</td>
                    <td class="px-4 py-3 text-end">
                        {{ \App\Support\Money\MoneyFormatter::format($statement['closing']) }}</td>
                </tr>
            </tfoot>
        </table>
    </div>
</x-layouts.admin>
