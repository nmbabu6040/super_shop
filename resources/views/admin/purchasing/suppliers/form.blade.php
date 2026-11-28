@php
    $isEditing = $supplier !== null;
    $pageTitle = $isEditing ? __('purchasing.suppliers.edit_title') : __('purchasing.suppliers.create_title');
@endphp
<x-layouts.admin :title="$pageTitle" :breadcrumbs="[
    [__('admin.menu.dashboard'), route('admin.dashboard')],
    [__('purchasing.suppliers.title'), route('admin.suppliers.index')],
    [$pageTitle, null],
]">
    <x-admin.page-header :title="$pageTitle" />

    <form method="POST"
        action="{{ $isEditing ? route('admin.suppliers.update', $supplier) : route('admin.suppliers.store') }}"
        x-data="{ busy: false }" x-on:submit="busy = true" x-on:pageshow.window="busy = false" class="space-y-6" novalidate>
        @csrf
        @if ($isEditing)
            @method('PUT')
        @endif

        <section class="rounded-card border border-line bg-surface-raised p-6 shadow-card">
            <div class="grid gap-4 sm:grid-cols-2">
                @if ($isEditing)
                    <div>
                        <p class="text-sm font-medium">{{ __('purchasing.suppliers.fields.code') }}</p>
                        <p class="mt-1 font-mono text-sm">{{ $supplier->code }}</p>
                    </div>
                @endif
                <x-admin.input name="name" :label="__('purchasing.suppliers.fields.name')" :value="$supplier?->name" :required="true" />
                <x-admin.input name="contact_person" :label="__('purchasing.suppliers.fields.contact_person')" :value="$supplier?->contact_person" />
                <x-admin.input name="phone" :label="__('purchasing.suppliers.fields.phone')" :value="$supplier?->phone" />
                <x-admin.input name="email" type="email" :label="__('purchasing.suppliers.fields.email')" :value="$supplier?->email" />
                <x-admin.input name="address" :label="__('purchasing.suppliers.fields.address')" :value="$supplier?->address" />
                <x-admin.input name="city" :label="__('purchasing.suppliers.fields.city')" :value="$supplier?->city" />
                <x-admin.input name="tax_id" :label="__('purchasing.suppliers.fields.tax_id')" :value="$supplier?->tax_id" />
            </div>
        </section>

        <section class="rounded-card border border-line bg-surface-raised p-6 shadow-card">
            <div class="grid gap-4 sm:grid-cols-2">
                <x-admin.input name="payment_terms_days" type="number" min="0" max="365" step="1"
                    :label="__('purchasing.suppliers.fields.payment_terms_days')" :value="$supplier?->payment_terms_days ?? 0" :required="true" :help="__('purchasing.suppliers.payment_terms_help')" />
                <x-admin.input name="credit_limit" type="number" min="0" step="0.01" :label="__('purchasing.suppliers.fields.credit_limit')"
                    :value="$supplier?->credit_limit" :help="__('purchasing.suppliers.credit_limit_help')" />
                <div class="sm:col-span-2">
                    <x-admin.input name="notes" :label="__('purchasing.suppliers.fields.notes')" :value="$supplier?->notes" />
                </div>
                <x-admin.checkbox name="is_active" :label="__('admin.common.active')" :checked="$supplier?->is_active ?? true" />
            </div>
        </section>

        <div class="flex items-center gap-3">
            <button type="submit" class="btn btn-primary"
                x-bind:disabled="busy">{{ __('admin.common.save') }}</button>
            <a href="{{ route('admin.suppliers.index') }}" class="btn btn-ghost">{{ __('admin.common.cancel') }}</a>
        </div>
    </form>
</x-layouts.admin>
