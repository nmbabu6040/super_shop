<?php

declare(strict_types=1);

namespace App\Services\Purchasing;

use App\Models\GoodsReceipt;
use App\Models\SupplierPayment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What is still unpaid: per goods receipt (total minus what was settled) and the advances (paid
 * but not yet assigned to a receipt). A receipt is settled by the allocations of payments that were
 * not voided and by the credit notes of posted purchase returns.
 */
final class SupplierPayableService
{
    /**
     * SQL of the amount already settled for a receipt: payments (not voided) plus posted purchase returns.
     */
    public const PAID_SQL = "((select COALESCE(SUM(a.amount), 0) from supplier_payment_allocations a join supplier_payments p on p.id = a.supplier_payment_id where a.goods_receipt_id = goods_receipts.id and p.voided_at is null) + (select COALESCE(SUM(pr.total), 0) from purchase_returns pr where pr.goods_receipt_id = goods_receipts.id and pr.status = 'posted'))";

    /**
     * The amount of a receipt that is already settled (payments and returns).
     */
    public function paidAmount(int $receiptId): string
    {
        $paid = DB::table('supplier_payment_allocations as a')
            ->join('supplier_payments as p', 'p.id', '=', 'a.supplier_payment_id')
            ->whereNull('p.voided_at')
            ->where('a.goods_receipt_id', $receiptId)
            ->sum('a.amount');

        $returned = DB::table('purchase_returns')
            ->where('goods_receipt_id', $receiptId)
            ->where('status', 'posted')
            ->sum('total');

        return bcadd(bcadd((string) $paid, (string) $returned, 2), '0', 2);
    }

    /**
     * Receipts of a supplier in one branch (null = head office) that still have an unpaid amount,
     * oldest due date first. Goes through the model, so branch-bound users only see their own branches.
     *
     * @return Collection<int, array{id: int, grn_number: string, invoice_number: ?string, receipt_date: string, due_date: ?string, total: string, paid: string, outstanding: string}>
     */
    public function outstandingReceipts(int $supplierId, ?int $branchId): Collection
    {
        return GoodsReceipt::query()
            ->where('supplier_id', $supplierId)
            ->when($branchId === null, fn ($query) => $query->whereNull('branch_id'), fn ($query) => $query->where('branch_id', $branchId))
            ->whereRaw('goods_receipts.total > ' . self::PAID_SQL)
            ->selectRaw('goods_receipts.*, ' . self::PAID_SQL . ' as paid_amount')
            ->orderBy('due_date')
            ->orderBy('id')
            ->get()
            ->map(static fn (GoodsReceipt $receipt): array => [
                'id' => (int) $receipt->getKey(),
                'grn_number' => $receipt->grn_number,
                'invoice_number' => $receipt->supplier_invoice_number,
                'receipt_date' => $receipt->receipt_date->format('Y-m-d'),
                'due_date' => $receipt->due_date?->format('Y-m-d'),
                'total' => (string) $receipt->total,
                'paid' => bcadd((string) $receipt->paid_amount, '0', 2),
                'outstanding' => bcsub((string) $receipt->total, (string) $receipt->paid_amount, 2),
            ])
            ->values();
    }

    /**
     * Money paid to the supplier that is not yet assigned to a receipt.
     */
    public function unallocatedAdvance(int $supplierId): string
    {
        $total = SupplierPayment::withoutBranchScope()
            ->where('supplier_id', $supplierId)
            ->whereNull('voided_at')
            ->selectRaw('COALESCE(SUM(amount - allocated_amount), 0) as advance')
            ->value('advance');

        return bcadd((string) $total, '0', 2);
    }
}
