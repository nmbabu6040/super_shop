<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Purchasing;

use App\Enums\SupplierPaymentMethod;
use App\Models\SupplierPayment;
use App\Support\Branch\BranchContext;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SupplierPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', SupplierPayment::class);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'supplier_id' => ['required', 'integer', Rule::exists('suppliers', 'id')->whereNull('deleted_at')],
            'branch_id' => ['nullable', 'integer'],
            'payment_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'method' => ['required', Rule::enum(SupplierPaymentMethod::class)],
            'amount' => ['required', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
            'allocations' => ['nullable', 'array', 'max:200'],
            'allocations.*' => ['nullable', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            foreach (array_keys((array) $this->input('allocations', [])) as $receiptId) {
                if (! is_numeric($receiptId)) {
                    $validator->errors()->add('allocations', __('payments.errors.invalid_allocation'));
                }
            }

            // A chosen branch must be one the user may use (restricted users are forced to their working branch).
            if ($this->filled('branch_id') && app(BranchContext::class)->restrictedBranchIds() === null) {
                $accessible = $this->user()->accessibleBranchesQuery()->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();

                if (! in_array((int) $this->input('branch_id'), $accessible, true)) {
                    $validator->errors()->add('branch_id', __('payments.errors.branch_missing'));
                }
            }
        });
    }

    /**
     * The data for the payment service. Branch-bound staff always pay from their working branch;
     * head office users choose a branch or leave it empty (head office).
     *
     * @return array<string, mixed>
     */
    public function toData(): array
    {
        $branchContext = app(BranchContext::class);
        $validated = $this->validated();

        $validated['branch_id'] = $branchContext->restrictedBranchIds() !== null
            ? $branchContext->activeBranchId()
            : ($this->filled('branch_id') ? (int) $this->input('branch_id') : null);

        return $validated;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'supplier_id' => __('payments.fields.supplier'),
            'branch_id' => __('payments.fields.branch'),
            'payment_date' => __('payments.fields.date'),
            'method' => __('payments.fields.method'),
            'amount' => __('payments.fields.amount'),
            'reference' => __('payments.fields.reference'),
            'notes' => __('payments.fields.notes'),
            'allocations.*' => __('payments.fields.allocate_now'),
        ];
    }
}
