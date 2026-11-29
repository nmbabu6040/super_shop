<?php

declare(strict_types=1);

namespace App\Services\Purchasing;

use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use Carbon\CarbonInterface;

/**
 * A supplier statement. Balances are "what we owe": credits (goods received) minus debits (payments).
 * A negative balance means the supplier owes us (an advance or an overpayment).
 */
final class SupplierLedgerService
{
    /**
     * @return array{
     *     opening: string,
     *     rows: list<array{date: string, type: string, description: string, debit: string, credit: string, balance: string}>,
     *     total_debit: string,
     *     total_credit: string,
     *     closing: string
     * }
     */
    public function statement(Supplier $supplier, CarbonInterface $from, CarbonInterface $to): array
    {
        $before = SupplierLedgerEntry::query()
            ->where('supplier_id', $supplier->getKey())
            ->whereDate('entry_date', '<', $from->format('Y-m-d'))
            ->selectRaw('COALESCE(SUM(credit), 0) as total_credit, COALESCE(SUM(debit), 0) as total_debit')
            ->first();

        $opening = bcsub((string) $before->total_credit, (string) $before->total_debit, 2);
        $balance = $opening;
        $totalDebit = '0.00';
        $totalCredit = '0.00';
        $rows = [];

        $entries = SupplierLedgerEntry::query()
            ->where('supplier_id', $supplier->getKey())
            ->whereDate('entry_date', '>=', $from->format('Y-m-d'))
            ->whereDate('entry_date', '<=', $to->format('Y-m-d'))
            ->orderBy('entry_date')
            ->orderBy('id')
            ->get();

        foreach ($entries as $entry) {
            $balance = bcadd(bcsub($balance, (string) $entry->debit, 2), (string) $entry->credit, 2);
            $totalDebit = bcadd($totalDebit, (string) $entry->debit, 2);
            $totalCredit = bcadd($totalCredit, (string) $entry->credit, 2);

            $rows[] = [
                'date' => $entry->entry_date->format('Y-m-d'),
                'type' => $entry->entry_type,
                'description' => $entry->description,
                'debit' => (string) $entry->debit,
                'credit' => (string) $entry->credit,
                'balance' => $balance,
            ];
        }

        return [
            'opening' => $opening,
            'rows' => $rows,
            'total_debit' => $totalDebit,
            'total_credit' => $totalCredit,
            'closing' => $balance,
        ];
    }
}
