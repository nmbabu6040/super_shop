<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Purchasing;

use App\Models\Supplier;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Date range of a supplier statement.
 */
class SupplierLedgerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('viewLedger', Supplier::class);
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isEmpty() && $this->filled('from') && $this->filled('to') && $this->input('to') < $this->input('from')) {
                $validator->errors()->add('to', __('journal.errors.range'));
            }
        });
    }

    public function from(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->filled('from') ? (string) $this->input('from') : now()->startOfYear()->format('Y-m-d'));
    }

    public function to(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->filled('to') ? (string) $this->input('to') : now()->format('Y-m-d'));
    }
}
