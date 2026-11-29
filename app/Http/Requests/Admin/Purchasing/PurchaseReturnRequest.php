<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Purchasing;

use App\Models\PurchaseReturn;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PurchaseReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', PurchaseReturn::class);
    }

    /**
     * Field-level checks. The service checks the rows against the receipt (what can still be returned)
     * and works out the credit itself.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'return_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'reason' => ['required', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.goods_receipt_line_id' => ['required', 'integer', Rule::exists('goods_receipt_lines', 'id')],
            'lines.*.quantity' => ['nullable', 'regex:/^\d{1,10}(\.\d{1,4})?$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'return_date' => __('returns.fields.return_date'),
            'reason' => __('returns.fields.reason'),
            'notes' => __('returns.fields.notes'),
            'lines' => __('returns.fields.lines'),
            'lines.*.quantity' => __('returns.fields.return_now'),
        ];
    }
}
