<?php

declare(strict_types=1);

namespace App\Services\Purchasing;

use App\Enums\PurchaseOrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Branch;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\DocumentNumberService;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Purchase orders. The server calculates every amount from quantity, cost, discount and VAT rate
 * (what the browser shows is only an estimate). A new order waits for approval by another person.
 */
final class PurchaseOrderService
{
    private const QUANTITY_PATTERN = '/^\d{1,10}(\.\d{1,4})?$/';

    private const MONEY_PATTERN = '/^\d{1,12}(\.\d{1,2})?$/';

    private const RATE_PATTERN = '/^\d{1,3}(\.\d{1,2})?$/';

    private const MAX_LINES = 100;

    public function __construct(private readonly DocumentNumberService $documentNumbers)
    {
    }

    /**
     * @param  array{supplier_id: int|string, warehouse_id: int|string, order_date: string, expected_date?: string|null, notes?: string|null, lines: array<int, array<string, mixed>>}  $data
     */
    public function create(array $data, User $creator): PurchaseOrder
    {
        $supplier = Supplier::query()->find((int) ($data['supplier_id'] ?? 0))
            ?? throw BusinessRuleException::translated('purchasing.errors.supplier_missing');

        if (! $supplier->is_active) {
            throw BusinessRuleException::translated('purchasing.errors.supplier_inactive', ['supplier' => $supplier->name]);
        }

        // Looked up across branches on purpose (central warehouses have no branch); whether the actor
        // may write to this warehouse's branch is enforced when the order is saved.
        $warehouse = Warehouse::withoutBranchScope()->find((int) ($data['warehouse_id'] ?? 0));

        if ($warehouse === null) {
            throw BusinessRuleException::translated('inventory.errors.warehouse_missing');
        }

        if (! $warehouse->is_active) {
            throw BusinessRuleException::translated('inventory.errors.warehouse_inactive', ['warehouse' => $warehouse->name]);
        }

        $orderDate = $this->parseDate((string) ($data['order_date'] ?? ''));

        if ($orderDate->isAfter(CarbonImmutable::today())) {
            throw BusinessRuleException::translated('purchasing.errors.future_date');
        }

        $expectedDate = isset($data['expected_date']) && trim((string) $data['expected_date']) !== ''
            ? $this->parseDate(trim((string) $data['expected_date']))
            : null;

        if ($expectedDate !== null && $expectedDate->isBefore($orderDate)) {
            throw BusinessRuleException::translated('purchasing.errors.expected_before_order');
        }

        $calculated = $this->calculateLines(array_values((array) ($data['lines'] ?? [])));
        $notes = isset($data['notes']) && trim((string) $data['notes']) !== '' ? mb_substr(trim((string) $data['notes']), 0, 500) : null;

        return DB::transaction(function () use ($supplier, $warehouse, $orderDate, $expectedDate, $notes, $calculated, $creator): PurchaseOrder {
            $order = new PurchaseOrder();
            $order->fill([
                'po_number' => $this->nextNumber($warehouse, $orderDate),
                'supplier_id' => $supplier->getKey(),
                'warehouse_id' => $warehouse->getKey(),
                'branch_id' => $warehouse->branch_id,
                'order_date' => $orderDate->format('Y-m-d'),
                'expected_date' => $expectedDate?->format('Y-m-d'),
                'notes' => $notes,
                'subtotal' => $calculated['subtotal'],
                'discount_total' => $calculated['discount_total'],
                'tax_total' => $calculated['tax_total'],
                'total' => $calculated['total'],
            ]);
            $order->forceFill([
                'status' => PurchaseOrderStatus::Pending,
                'created_by' => $creator->getKey(),
            ])->save();

            foreach ($calculated['lines'] as $index => $line) {
                PurchaseOrderLine::query()->create([
                    ...$line,
                    'purchase_order_id' => $order->getKey(),
                    'line_number' => $index + 1,
                ]);
            }

            return $order->load('lines');
        });
    }

    public function approve(PurchaseOrder $order, User $approver): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $approver): PurchaseOrder {
            $locked = PurchaseOrder::withoutBranchScope()->lockForUpdate()->findOrFail($order->getKey());

            if ($locked->status !== PurchaseOrderStatus::Pending) {
                throw BusinessRuleException::translated('accounting.errors.not_pending');
            }

            // Maker-checker: nobody approves their own order (a super administrator excepted).
            if ((int) $locked->created_by === (int) $approver->getKey() && ! $approver->isSuperAdmin()) {
                throw BusinessRuleException::translated('accounting.errors.self_approval');
            }

            $locked->forceFill([
                'status' => PurchaseOrderStatus::Approved,
                'reviewed_by' => $approver->getKey(),
                'reviewed_at' => now(),
            ])->save();

            return $locked;
        });
    }

    public function reject(PurchaseOrder $order, User $reviewer, string $reason): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $reviewer, $reason): PurchaseOrder {
            $locked = PurchaseOrder::withoutBranchScope()->lockForUpdate()->findOrFail($order->getKey());

            if ($locked->status !== PurchaseOrderStatus::Pending) {
                throw BusinessRuleException::translated('accounting.errors.not_pending');
            }

            $locked->forceFill([
                'status' => PurchaseOrderStatus::Rejected,
                'reviewed_by' => $reviewer->getKey(),
                'reviewed_at' => now(),
                'rejection_reason' => mb_substr($reason, 0, 255),
            ])->save();

            return $locked;
        });
    }

    /**
     * An approved order can be cancelled as long as no goods were received against it.
     */
    public function cancel(PurchaseOrder $order, User $actor, string $reason): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $actor, $reason): PurchaseOrder {
            $locked = PurchaseOrder::withoutBranchScope()->lockForUpdate()->findOrFail($order->getKey());

            if ($locked->status !== PurchaseOrderStatus::Approved) {
                throw BusinessRuleException::translated('purchasing.errors.not_cancellable');
            }

            $hasReceipts = PurchaseOrderLine::query()
                ->where('purchase_order_id', $locked->getKey())
                ->where('received_quantity', '>', 0)
                ->exists();

            if ($hasReceipts) {
                throw BusinessRuleException::translated('purchasing.errors.has_receipts');
            }

            $locked->forceFill([
                'status' => PurchaseOrderStatus::Cancelled,
                'cancelled_by' => $actor->getKey(),
                'cancelled_at' => now(),
                'cancellation_reason' => mb_substr($reason, 0, 255),
            ])->save();

            return $locked;
        });
    }

    /**
     * Checks the requested lines and works out every amount.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{lines: list<array<string, mixed>>, subtotal: string, discount_total: string, tax_total: string, total: string}
     */
    private function calculateLines(array $rows): array
    {
        if ($rows === [] || count($rows) > self::MAX_LINES) {
            throw BusinessRuleException::translated('purchasing.errors.line_count', ['max' => self::MAX_LINES]);
        }

        $variants = ProductVariant::query()
            ->with('product.taxRate')
            ->whereIn('id', array_map(static fn (array $row): int => (int) ($row['variant_id'] ?? 0), $rows))
            ->get()
            ->keyBy('id');

        $lines = [];
        $seenVariantIds = [];
        $subtotal = '0.00';
        $discountTotal = '0.00';
        $taxTotal = '0.00';

        foreach ($rows as $row) {
            $variant = $variants->get((int) ($row['variant_id'] ?? 0))
                ?? throw BusinessRuleException::translated('purchasing.errors.variant_missing');

            if (in_array($variant->getKey(), $seenVariantIds, true)) {
                throw BusinessRuleException::translated('purchasing.errors.duplicate_line');
            }

            $seenVariantIds[] = $variant->getKey();

            $quantityText = trim((string) ($row['quantity'] ?? ''));

            if (preg_match(self::QUANTITY_PATTERN, $quantityText) !== 1 || bccomp($quantityText, '0', 4) !== 1) {
                throw BusinessRuleException::translated('purchasing.errors.invalid_quantity', ['quantity' => $quantityText]);
            }

            $costText = trim((string) ($row['unit_cost'] ?? ''));

            if (preg_match(self::QUANTITY_PATTERN, $costText) !== 1 || bccomp($costText, '0', 4) !== 1) {
                throw BusinessRuleException::translated('purchasing.errors.invalid_cost', ['cost' => $costText]);
            }

            $discountText = trim((string) ($row['discount_amount'] ?? '')) === '' ? '0' : trim((string) $row['discount_amount']);

            if (preg_match(self::MONEY_PATTERN, $discountText) !== 1) {
                throw BusinessRuleException::translated('purchasing.errors.invalid_discount', ['discount' => $discountText]);
            }

            // The VAT rate typed on the line, else the product's own rate.
            $rateText = trim((string) ($row['tax_rate'] ?? '')) === ''
                ? (string) ($variant->product->taxRate?->rate ?? '0')
                : trim((string) $row['tax_rate']);

            if (preg_match(self::RATE_PATTERN, $rateText) !== 1 || bccomp($rateText, '100', 2) === 1) {
                throw BusinessRuleException::translated('purchasing.errors.invalid_tax_rate', ['rate' => $rateText]);
            }

            $quantity = bcadd($quantityText, '0', 4);
            $unitCost = bcadd($costText, '0', 4);
            $discount = bcadd($discountText, '0', 2);
            $taxRate = bcadd($rateText, '0', 2);

            $gross = Decimal::round(bcmul($quantity, $unitCost, 8), 2);

            if (bccomp($discount, $gross, 2) === 1) {
                throw BusinessRuleException::translated('purchasing.errors.discount_too_high');
            }

            $taxable = bcsub($gross, $discount, 2);
            $tax = Decimal::round(bcdiv(bcmul($taxable, $taxRate, 8), '100', 8), 2);

            $lines[] = [
                'variant_id' => $variant->getKey(),
                'quantity' => $quantity,
                'unit_cost' => $unitCost,
                'gross_amount' => $gross,
                'discount_amount' => $discount,
                'tax_rate' => $taxRate,
                'tax_amount' => $tax,
                'line_total' => bcadd($taxable, $tax, 2),
            ];

            $subtotal = bcadd($subtotal, $gross, 2);
            $discountTotal = bcadd($discountTotal, $discount, 2);
            $taxTotal = bcadd($taxTotal, $tax, 2);
        }

        return [
            'lines' => $lines,
            'subtotal' => $subtotal,
            'discount_total' => $discountTotal,
            'tax_total' => $taxTotal,
            'total' => bcadd(bcsub($subtotal, $discountTotal, 2), $taxTotal, 2),
        ];
    }

    private function parseDate(string $date): CarbonImmutable
    {
        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $date);

        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw BusinessRuleException::translated('inventory.errors.invalid_date', ['date' => $date]);
        }

        return $parsed;
    }

    /**
     * Numbers are per branch and year: PO-<branch code or HO>-<year>-000001.
     */
    private function nextNumber(Warehouse $warehouse, CarbonImmutable $orderDate): string
    {
        $branchCode = $warehouse->branch_id !== null
            ? (string) (Branch::withTrashed()->whereKey($warehouse->branch_id)->value('code') ?? 'BR' . $warehouse->branch_id)
            : 'HO';
        $year = $orderDate->format('Y');

        return $this->documentNumbers->next("purchase_order:{$branchCode}:{$year}", "PO-{$branchCode}-{$year}-");
    }
}
