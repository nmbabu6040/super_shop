<?php

declare(strict_types=1);

namespace App\Services\Purchasing;

use App\Models\GoodsReceipt;
use App\Models\Supplier;
use Carbon\CarbonInterface;

/**
 * Unpaid goods receipts grouped by how long they are overdue, per supplier. It reads through the
 * receipt model, so branch-bound users only see the receipts of their own branches.
 */
final class PayablesAgingService
{
    public const BUCKETS = ['not_due', 'd1_30', 'd31_60', 'd61_90', 'over_90'];

    /**
     * @return array{rows: list<array<string, mixed>>, totals: array<string, string>}
     */
    public function report(CarbonInterface $asOf): array
    {
        $receipts = GoodsReceipt::query()
            ->with('supplier')
            ->whereRaw('goods_receipts.total > ' . SupplierPayableService::PAID_SQL)
            ->selectRaw('goods_receipts.*, ' . SupplierPayableService::PAID_SQL . ' as paid_amount')
            ->get();

        $bySupplier = [];

        foreach ($receipts as $receipt) {
            $outstanding = bcsub((string) $receipt->total, (string) $receipt->paid_amount, 2);
            $dueDate = ($receipt->due_date ?? $receipt->receipt_date)->startOfDay();
            $daysOverdue = (int) $dueDate->diffInDays($asOf->startOfDay(), false);
            $bucket = $this->bucketFor($daysOverdue);

            $bySupplier[$receipt->supplier_id] ??= ['supplier' => $receipt->supplier, ...array_fill_keys([...self::BUCKETS, 'total'], '0.00')];
            $bySupplier[$receipt->supplier_id][$bucket] = bcadd($bySupplier[$receipt->supplier_id][$bucket], $outstanding, 2);
            $bySupplier[$receipt->supplier_id]['total'] = bcadd($bySupplier[$receipt->supplier_id]['total'], $outstanding, 2);
        }

        $rows = array_values($bySupplier);
        usort($rows, static fn (array $first, array $second): int => strcasecmp((string) $first['supplier']->name, (string) $second['supplier']->name));

        $totals = array_fill_keys([...self::BUCKETS, 'total'], '0.00');

        foreach ($rows as $row) {
            foreach (array_keys($totals) as $key) {
                $totals[$key] = bcadd($totals[$key], $row[$key], 2);
            }
        }

        return ['rows' => $rows, 'totals' => $totals];
    }

    private function bucketFor(int $daysOverdue): string
    {
        return match (true) {
            $daysOverdue <= 0 => 'not_due',
            $daysOverdue <= 30 => 'd1_30',
            $daysOverdue <= 60 => 'd31_60',
            $daysOverdue <= 90 => 'd61_90',
            default => 'over_90',
        };
    }
}
