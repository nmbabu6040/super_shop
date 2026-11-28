<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Purchasing;

use App\Models\PurchaseOrder;
use App\Models\Warehouse;
use App\Support\Branch\BranchContext;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PurchaseOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', PurchaseOrder::class);
    }

    /**
     * Field-level checks. Amounts and business rules are checked again, and calculated, by the service.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'supplier_id' => ['required', 'integer', Rule::exists('suppliers', 'id')->whereNull('deleted_at')],
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->whereNull('deleted_at')],
            'order_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'expected_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:order_date'],
            'notes' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.variant_id' => ['required', 'integer', Rule::exists('product_variants', 'id')->whereNull('deleted_at')],
            'lines.*.quantity' => ['required', 'regex:/^\d{1,10}(\.\d{1,4})?$/'],
            'lines.*.unit_cost' => ['required', 'regex:/^\d{1,10}(\.\d{1,4})?$/'],
            'lines.*.discount_amount' => ['nullable', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'lines.*.tax_rate' => ['nullable', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
        ];
    }

    /**
     * The warehouse must belong to a branch the user may use; a central warehouse (no branch)
     * can only be used by head office users.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $warehouse = Warehouse::withoutBranchScope()->find((int) $this->input('warehouse_id'));

            if ($warehouse === null) {
                return;
            }

            $restrictedBranchIds = app(BranchContext::class)->restrictedBranchIds();
            $isAllowed = $warehouse->branch_id === null
                ? $restrictedBranchIds === null
                : $restrictedBranchIds === null || in_array((int) $warehouse->branch_id, $restrictedBranchIds, true);

            if (! $isAllowed) {
                $validator->errors()->add('warehouse_id', __('inventory.errors.warehouse_not_allowed'));
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'supplier_id' => __('purchasing.fields.supplier'),
            'warehouse_id' => __('purchasing.fields.warehouse'),
            'order_date' => __('purchasing.fields.order_date'),
            'expected_date' => __('purchasing.fields.expected_date'),
            'notes' => __('purchasing.fields.notes'),
            'lines' => __('purchasing.fields.lines'),
            'lines.*.variant_id' => __('purchasing.fields.product'),
            'lines.*.quantity' => __('purchasing.fields.quantity'),
            'lines.*.unit_cost' => __('purchasing.fields.unit_cost'),
            'lines.*.discount_amount' => __('purchasing.fields.discount'),
            'lines.*.tax_rate' => __('purchasing.fields.tax_rate'),
        ];
    }
}
