<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Purchasing;

use App\Models\GoodsReceipt;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GoodsReceiptRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', GoodsReceipt::class);
    }

    /**
     * Field-level checks. The service checks the rows against the order (outstanding quantities,
     * batches, expiry) and works out every amount itself.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'receipt_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'supplier_invoice_number' => ['nullable', 'string', 'max:60'],
            'supplier_invoice_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.purchase_order_line_id' => ['required', 'integer', Rule::exists('purchase_order_lines', 'id')],
            'lines.*.quantity' => ['nullable', 'regex:/^\d{1,10}(\.\d{1,4})?$/'],
            'lines.*.batch_number' => ['nullable', 'string', 'max:60'],
            'lines.*.expiry_date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'receipt_date' => __('receipts.fields.receipt_date'),
            'supplier_invoice_number' => __('receipts.fields.invoice_number'),
            'supplier_invoice_date' => __('receipts.fields.invoice_date'),
            'notes' => __('receipts.fields.notes'),
            'lines' => __('receipts.fields.lines'),
            'lines.*.quantity' => __('receipts.fields.receive_now'),
            'lines.*.batch_number' => __('receipts.fields.batch'),
            'lines.*.expiry_date' => __('receipts.fields.expiry'),
        ];
    }
}
