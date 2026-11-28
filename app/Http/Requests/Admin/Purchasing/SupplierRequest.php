<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Purchasing;

use App\Models\Supplier;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SupplierRequest extends FormRequest
{
    public function authorize(): bool
    {
        $supplier = $this->route('supplier');

        return $supplier instanceof Supplier
            ? $this->user()->can('update', $supplier)
            : $this->user()->can('create', Supplier::class);
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'is_active' => $this->has('is_active') ? $this->boolean('is_active') : true,
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $supplier = $this->route('supplier');

        return [
            'name' => [
                'required',
                'string',
                'max:150',
                Rule::unique('suppliers', 'name')->whereNull('deleted_at')->ignore($supplier instanceof Supplier ? $supplier->getKey() : null),
            ],
            'contact_person' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'regex:/^[0-9+()\-\s]{6,20}$/'],
            'email' => ['nullable', 'email', 'max:150'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:80'],
            'tax_id' => ['nullable', 'string', 'max:30'],
            'payment_terms_days' => ['required', 'integer', 'min:0', 'max:365'],
            'credit_limit' => ['nullable', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'notes' => ['nullable', 'string', 'max:500'],
            'is_active' => ['boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => __('purchasing.suppliers.fields.name'),
            'contact_person' => __('purchasing.suppliers.fields.contact_person'),
            'phone' => __('purchasing.suppliers.fields.phone'),
            'email' => __('purchasing.suppliers.fields.email'),
            'address' => __('purchasing.suppliers.fields.address'),
            'city' => __('purchasing.suppliers.fields.city'),
            'tax_id' => __('purchasing.suppliers.fields.tax_id'),
            'payment_terms_days' => __('purchasing.suppliers.fields.payment_terms_days'),
            'credit_limit' => __('purchasing.suppliers.fields.credit_limit'),
            'notes' => __('purchasing.suppliers.fields.notes'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone.regex' => __('purchasing.errors.invalid_phone'),
            'credit_limit.regex' => __('purchasing.errors.invalid_amount'),
        ];
    }
}
