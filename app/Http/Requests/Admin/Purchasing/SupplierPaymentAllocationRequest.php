<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Purchasing;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Assigning part of an advance to receipts. Authorization is checked by the controller through the policy.
 */
class SupplierPaymentAllocationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'allocations' => ['required', 'array', 'min:1', 'max:200'],
            'allocations.*' => ['nullable', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'allocations' => __('payments.fields.allocate_now'),
            'allocations.*' => __('payments.fields.allocate_now'),
        ];
    }
}
