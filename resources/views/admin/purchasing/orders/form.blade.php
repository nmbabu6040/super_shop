@php
    $fieldClasses =
        'w-full rounded-xl border border-line bg-surface-raised px-3 py-2 text-sm text-ink outline-none transition focus:border-brand-500 focus:ring-4 focus:ring-brand-500/20';
@endphp
<x-layouts.admin :title="__('purchasing.orders.create_title')" :breadcrumbs="[
    [__('admin.menu.dashboard'), route('admin.dashboard')],
    [__('purchasing.orders.title'), route('admin.purchase-orders.index')],
    [__('purchasing.orders.create_title'), null],
]">
    <x-admin.page-header :title="__('purchasing.orders.create_title')" :subtitle="__('purchasing.orders.pending_note')" />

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

    <form method="POST" action="{{ route('admin.purchase-orders.store') }}" x-data="{
        busy: false,
        lines: @js($initialLines),
        nextUid: {{ count($initialLines) + 1 }},
        searchUrl: @js(route('admin.purchase-variants.search')),
        async search(line) {
            if (line.query.trim().length < 2) { line.results = []; return; }
            const params = new URLSearchParams({ q: line.query.trim() });
            const response = await fetch(this.searchUrl + '?' + params.toString(), { headers: { Accept: 'application/json' } });
            if (response.ok) { line.results = await response.json();
                line.open = true; }
        },
        pick(line, result) {
            Object.assign(line, {
                variant_id: result.id,
                label: result.label,
                unit: result.unit || '',
                unit_cost: line.unit_cost || result.cost_price,
                tax_rate: line.tax_rate || result.tax_rate,
                query: '',
                results: [],
                open: false,
            });
        },
        clearPick(line) { Object.assign(line, { variant_id: '', label: '', unit: '' }); },
        addLine() {
            if (this.lines.length < 100) {
                this.lines.push({ uid: this.nextUid++, variant_id: '', label: '', unit: '', quantity: '', unit_cost: '', discount_amount: '', tax_rate: '', query: '', results: [], open: false });
            }
        },
        removeLine(index) { if (this.lines.length > 1) { this.lines.splice(index, 1); } },
        num(value) { return parseFloat(value || 0) || 0; },
        gross(line) { return Math.round(this.num(line.quantity) * this.num(line.unit_cost) * 100); },
        discount(line) { return Math.round(this.num(line.discount_amount) * 100); },
        tax(line) { return Math.round((this.gross(line) - this.discount(line)) * this.num(line.tax_rate) / 100); },
        lineTotal(line) { return this.gross(line) - this.discount(line) + this.tax(line); },
        total() { return this.lines.reduce((sum, line) => sum + this.lineTotal(line), 0); },
        format(cents) { return (cents / 100).toFixed(2); },
    }"
        x-on:submit="busy = true" x-on:pageshow.window="busy = false" class="space-y-6" novalidate>
        @csrf

        <section class="rounded-card border border-line bg-surface-raised p-6 shadow-card">
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <label for="supplier_id"
                        class="mb-1.5 block text-sm font-medium">{{ __('purchasing.fields.supplier') }}</label>
                    <select id="supplier_id" name="supplier_id" class="{{ $fieldClasses }}" required>
                        <option value="">{{ __('admin.common.select') }}</option>
                        @foreach ($suppliers as $supplier)
                            <option value="{{ $supplier->id }}" @selected((string) old('supplier_id') === (string) $supplier->id)>{{ $supplier->name }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="warehouse_id"
                        class="mb-1.5 block text-sm font-medium">{{ __('purchasing.fields.warehouse') }}</label>
                    <select id="warehouse_id" name="warehouse_id" class="{{ $fieldClasses }}" required>
                        <option value="">{{ __('admin.common.select') }}</option>
                        @foreach ($warehouses as $warehouse)
                            <option value="{{ $warehouse->id }}" @selected((string) old('warehouse_id') === (string) $warehouse->id)>{{ $warehouse->name }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <x-admin.input name="order_date" type="date" :label="__('purchasing.fields.order_date')" :value="old('order_date', $defaultDate)" :required="true" />
                <x-admin.input name="expected_date" type="date" :label="__('purchasing.fields.expected_date')" />
                <div class="sm:col-span-2 lg:col-span-4">
                    <x-admin.input name="notes" :label="__('purchasing.fields.notes')" />
                </div>
            </div>
        </section>

        <section class="rounded-card border border-line bg-surface-raised p-6 shadow-card">
            <h2 class="mb-4 text-lg font-semibold">{{ __('purchasing.fields.lines') }}</h2>

            <div class="space-y-3">
                <template x-for="(line, index) in lines" x-bind:key="line.uid">
                    <div class="space-y-3 rounded-xl border border-line p-3">
                        <input type="hidden" x-bind:name="`lines[${index}][variant_id]`"
                            x-bind:value="line.variant_id">

                        <div class="relative">
                            <div x-show="line.variant_id" class="flex flex-wrap items-center justify-between gap-2">
                                <span class="font-medium" x-text="line.label"></span>
                                <button type="button"
                                    class="text-xs font-medium text-brand-700 hover:underline dark:text-brand-300"
                                    x-on:click="clearPick(line)">{{ __('purchasing.orders.change_product') }}</button>
                            </div>
                            <div x-show="! line.variant_id">
                                <input type="search" class="{{ $fieldClasses }}"
                                    placeholder="{{ __('purchasing.orders.search_product') }}" x-model="line.query"
                                    x-on:input.debounce.300ms="search(line)" autocomplete="off">
                                <ul x-show="line.open && line.results.length" x-cloak
                                    class="absolute z-10 mt-1 max-h-64 w-full overflow-y-auto rounded-xl border border-line bg-surface-raised shadow-card">
                                    <template x-for="result in line.results" x-bind:key="result.id">
                                        <li>
                                            <button type="button"
                                                class="block w-full px-3 py-2 text-start text-sm hover:bg-surface"
                                                x-on:click="pick(line, result)"
                                                x-text="result.label + (result.barcode ? ' · ' + result.barcode : '')"></button>
                                        </li>
                                    </template>
                                </ul>
                            </div>
                        </div>

                        <div class="grid gap-3 sm:grid-cols-5">
                            <div>
                                <label class="mb-1 block text-xs font-medium">{{ __('purchasing.fields.quantity') }}
                                    <span x-text="line.unit ? '(' + line.unit + ')' : ''"></span></label>
                                <input type="text" inputmode="decimal" class="{{ $fieldClasses }}"
                                    x-model="line.quantity" x-bind:name="`lines[${index}][quantity]`">
                            </div>
                            <div>
                                <label
                                    class="mb-1 block text-xs font-medium">{{ __('purchasing.fields.unit_cost') }}</label>
                                <input type="text" inputmode="decimal" class="{{ $fieldClasses }}"
                                    x-model="line.unit_cost" x-bind:name="`lines[${index}][unit_cost]`">
                            </div>
                            <div>
                                <label
                                    class="mb-1 block text-xs font-medium">{{ __('purchasing.fields.discount') }}</label>
                                <input type="text" inputmode="decimal" class="{{ $fieldClasses }}"
                                    x-model="line.discount_amount" x-bind:name="`lines[${index}][discount_amount]`">
                            </div>
                            <div>
                                <label class="mb-1 block text-xs font-medium">{{ __('purchasing.fields.tax_rate') }}
                                    (%)</label>
                                <input type="text" inputmode="decimal" class="{{ $fieldClasses }}"
                                    x-model="line.tax_rate" x-bind:name="`lines[${index}][tax_rate]`">
                            </div>
                            <div class="flex items-end justify-between gap-2">
                                <div>
                                    <p class="text-xs text-ink-muted">{{ __('purchasing.fields.line_total') }}</p>
                                    <p class="font-semibold" x-text="format(lineTotal(line))"></p>
                                </div>
                                <button type="button" class="btn btn-ghost text-red-600" x-on:click="removeLine(index)"
                                    x-bind:disabled="lines.length <= 1"
                                    aria-label="{{ __('purchasing.orders.remove_line') }}">
                                    <x-ui.icon name="trash" class="size-4" />
                                </button>
                            </div>
                        </div>
                    </div>
                </template>
            </div>

            <button type="button" class="btn btn-ghost mt-4" x-on:click="addLine()">
                <x-ui.icon name="plus" class="size-4" />
                {{ __('purchasing.orders.add_line') }}
            </button>

            <div class="mt-6 text-end">
                <p class="text-sm text-ink-muted">{{ __('purchasing.fields.total') }}</p>
                <p class="text-xl font-semibold" x-text="format(total())"></p>
                <p class="text-xs text-ink-muted">{{ __('purchasing.orders.estimate_note') }}</p>
            </div>
        </section>

        <div class="flex items-center gap-3">
            <button type="submit" class="btn btn-primary"
                x-bind:disabled="busy">{{ __('purchasing.orders.submit') }}</button>
            <a href="{{ route('admin.purchase-orders.index') }}"
                class="btn btn-ghost">{{ __('admin.common.cancel') }}</a>
        </div>
    </form>
</x-layouts.admin>
