<?php

declare(strict_types=1);

namespace App\Services\Purchasing;

use App\Models\SupplierLedgerEntry;

/**
 * What we owe a supplier: credits (goods received) minus debits (payments, returns).
 */
final class SupplierBalanceService
{
    public function balance(int $supplierId): string
    {
        $totals = SupplierLedgerEntry::query()
            ->where('supplier_id', $supplierId)
            ->selectRaw('COALESCE(SUM(credit), 0) as total_credit, COALESCE(SUM(debit), 0) as total_debit')
            ->first();

        return bcsub((string) $totals->total_credit, (string) $totals->total_debit, 2);
    }
}
