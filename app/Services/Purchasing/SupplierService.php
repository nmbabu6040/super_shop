<?php

declare(strict_types=1);

namespace App\Services\Purchasing;

use App\Exceptions\BusinessRuleException;
use App\Models\Supplier;
use App\Services\Accounting\DocumentNumberService;
use Illuminate\Support\Facades\DB;

final class SupplierService
{
    public function __construct(private readonly DocumentNumberService $documentNumbers)
    {
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Supplier
    {
        return DB::transaction(function () use ($data): Supplier {
            $supplier = new Supplier();
            $supplier->fill($this->attributes($data));
            // The code is generated, never typed: SUP-000001, SUP-000002 ...
            $supplier->forceFill(['code' => $this->documentNumbers->next('supplier', 'SUP-')])->save();

            return $supplier;
        });
    }

    /**
     * @param  array<string, mixed>  $data  The code never changes.
     */
    public function update(Supplier $supplier, array $data): Supplier
    {
        $supplier->fill($this->attributes($data))->save();

        return $supplier;
    }

    public function delete(Supplier $supplier): void
    {
        if ($supplier->purchaseOrders()->exists()) {
            throw BusinessRuleException::translated('purchasing.errors.supplier_has_orders');
        }

        $supplier->delete();
    }

    public function restore(Supplier $supplier): void
    {
        $supplier->restore();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        $text = static fn (string $key): ?string => isset($data[$key]) && trim((string) $data[$key]) !== '' ? trim((string) $data[$key]) : null;

        return [
            'name' => trim((string) $data['name']),
            'contact_person' => $text('contact_person'),
            'phone' => $text('phone'),
            'email' => $text('email') === null ? null : strtolower((string) $text('email')),
            'address' => $text('address'),
            'city' => $text('city'),
            'tax_id' => $text('tax_id'),
            'payment_terms_days' => (int) ($data['payment_terms_days'] ?? 0),
            'credit_limit' => $text('credit_limit'),
            'notes' => $text('notes'),
            'is_active' => (bool) ($data['is_active'] ?? true),
        ];
    }
}
