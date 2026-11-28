<?php

declare(strict_types=1);

namespace App\Services\Purchasing;

use App\Enums\PurchaseOrderStatus;
use App\Enums\StockMovementType;
use App\Enums\SystemAccount;
use App\Exceptions\BusinessRuleException;
use App\Models\Branch;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Models\JournalEntry;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\User;
use App\Services\Accounting\AccountRegistry;
use App\Services\Accounting\DocumentNumberService;
use App\Services\Accounting\JournalService;
use App\Services\Inventory\BatchService;
use App\Services\Inventory\StockService;
use App\Support\Accounting\JournalDraft;
use App\Support\Accounting\JournalLineDraft;
use App\Support\Inventory\StockChange;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Receiving goods against an approved purchase order. In ONE transaction a receipt
 *  - adds the stock (with batch and expiry where the product needs them) at the discounted cost,
 *    which moves the warehouse's weighted-average cost;
 *  - records how much of every order line has arrived (partial deliveries are fine, over-delivery is refused);
 *  - posts the accounting entry: Inventory + Input VAT against Accounts Payable;
 *  - adds the amount to what we owe the supplier.
 * If anything fails (closed accounting period, no stock rights for the branch...) nothing at all is saved.
 */
final class GoodsReceiptService
{
    private const QUANTITY_PATTERN = '/^\d{1,10}(\.\d{1,4})?$/';

    private const BATCH_PATTERN = '/^[A-Z0-9][A-Z0-9._\/-]{0,59}$/';

    public function __construct(
        private readonly StockService $stockService,
        private readonly BatchService $batchService,
        private readonly JournalService $journalService,
        private readonly AccountRegistry $accountRegistry,
        private readonly DocumentNumberService $documentNumbers,
    ) {
    }

    public function assertReceivable(PurchaseOrder $order): void
    {
        if (! in_array($order->status, [PurchaseOrderStatus::Approved, PurchaseOrderStatus::PartiallyReceived], true)) {
            throw BusinessRuleException::translated('receipts.errors.not_receivable');
        }
    }

    /**
     * @param  array{receipt_date: string, supplier_invoice_number?: string|null, supplier_invoice_date?: string|null, notes?: string|null, lines: array<int, array<string, mixed>>}  $data
     */
    public function receive(PurchaseOrder $order, array $data, User $actor): GoodsReceipt
    {
        $receiptDate = $this->parseDate((string) ($data['receipt_date'] ?? ''));

        if ($receiptDate->isAfter(CarbonImmutable::today())) {
            throw BusinessRuleException::translated('receipts.errors.future_date');
        }

        $invoiceNumber = isset($data['supplier_invoice_number']) && trim((string) $data['supplier_invoice_number']) !== ''
            ? mb_substr(trim((string) $data['supplier_invoice_number']), 0, 60)
            : null;

        $invoiceDate = isset($data['supplier_invoice_date']) && trim((string) $data['supplier_invoice_date']) !== ''
            ? $this->parseDate(trim((string) $data['supplier_invoice_date']))
            : null;

        if ($invoiceDate !== null && $invoiceDate->isAfter(CarbonImmutable::today())) {
            throw BusinessRuleException::translated('receipts.errors.future_date');
        }

        $notes = isset($data['notes']) && trim((string) $data['notes']) !== '' ? mb_substr(trim((string) $data['notes']), 0, 500) : null;

        return DB::transaction(function () use ($order, $data, $actor, $receiptDate, $invoiceNumber, $invoiceDate, $notes): GoodsReceipt {
            // Locked, so two people cannot receive the same goods at the same moment.
            $lockedOrder = PurchaseOrder::withoutBranchScope()->lockForUpdate()->findOrFail($order->getKey());
            $this->assertReceivable($lockedOrder);

            if ($receiptDate->startOfDay()->lt($lockedOrder->order_date->startOfDay())) {
                throw BusinessRuleException::translated('receipts.errors.before_order');
            }

            if ($invoiceNumber !== null && GoodsReceipt::withoutBranchScope()
                ->where('supplier_id', $lockedOrder->supplier_id)
                ->where('supplier_invoice_number', $invoiceNumber)
                ->exists()
            ) {
                throw BusinessRuleException::translated('receipts.errors.invoice_exists', ['number' => $invoiceNumber]);
            }

            $orderLines = PurchaseOrderLine::query()
                ->with('variant.product')
                ->where('purchase_order_id', $lockedOrder->getKey())
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $rows = $this->prepareRows((array) ($data['lines'] ?? []), $orderLines);
            $this->assertNotOverReceived($rows, $orderLines);

            $warehouse = $lockedOrder->warehouse()->firstOrFail();
            $supplier = Supplier::withTrashed()->findOrFail($lockedOrder->supplier_id);

            // The amounts of the receipt, worked out from the ORDERED prices (before anything is saved).
            $subtotal = $discountTotal = $taxTotal = '0.00';

            foreach ($rows as $index => $row) {
                $amounts = $this->amountsFor($row, $row['order_line']);
                $rows[$index]['amounts'] = $amounts;
                $subtotal = bcadd($subtotal, $amounts['gross'], 2);
                $discountTotal = bcadd($discountTotal, $amounts['discount'], 2);
                $taxTotal = bcadd($taxTotal, $amounts['tax'], 2);
            }

            $taxableTotal = bcsub($subtotal, $discountTotal, 2);
            $total = bcadd($taxableTotal, $taxTotal, 2);

            $receipt = new GoodsReceipt();
            $receipt->fill([
                'grn_number' => $this->nextNumber($warehouse->branch_id, $receiptDate),
                'purchase_order_id' => $lockedOrder->getKey(),
                'supplier_id' => $lockedOrder->supplier_id,
                'warehouse_id' => $lockedOrder->warehouse_id,
                'branch_id' => $lockedOrder->branch_id,
                'receipt_date' => $receiptDate->format('Y-m-d'),
                'supplier_invoice_number' => $invoiceNumber,
                'supplier_invoice_date' => $invoiceDate?->format('Y-m-d'),
                'due_date' => ($invoiceDate ?? $receiptDate)->addDays((int) $supplier->payment_terms_days)->format('Y-m-d'),
                'notes' => $notes,
                'subtotal' => $subtotal,
                'discount_total' => $discountTotal,
                'tax_total' => $taxTotal,
                'total' => $total,
            ]);
            $receipt->forceFill(['created_by' => $actor->getKey()])->save();

            // A fixed order (variant, batch) keeps concurrent receipts from locking each other.
            usort($rows, static fn (array $first, array $second): int => [$first['order_line']->variant_id, $first['batch_number'] ?? '']
                <=> [$second['order_line']->variant_id, $second['batch_number'] ?? '']);

            $inventoryValue = '0.00';

            foreach ($rows as $index => $row) {
                $orderLine = $row['order_line'];
                $amounts = $row['amounts'];

                $batchId = $row['product']->track_batches
                    ? $this->batchService->findOrCreate((int) $orderLine->variant_id, (string) $row['batch_number'], $row['expiry_date'])->getKey()
                    : null;

                $movement = $this->stockService->apply(new StockChange(
                    (int) $lockedOrder->warehouse_id,
                    (int) $orderLine->variant_id,
                    StockMovementType::PurchaseReceipt,
                    $row['quantity'],
                    $batchId,
                    $amounts['stock_unit_cost'],
                    'goods_receipt',
                    (int) $receipt->getKey(),
                    null,
                    now(),
                ));

                GoodsReceiptLine::query()->create([
                    'goods_receipt_id' => $receipt->getKey(),
                    'purchase_order_line_id' => $orderLine->getKey(),
                    'variant_id' => $orderLine->variant_id,
                    'line_number' => $index + 1,
                    'quantity' => $row['quantity'],
                    'batch_id' => $batchId,
                    'unit_cost' => $orderLine->unit_cost,
                    'gross_amount' => $amounts['gross'],
                    'discount_amount' => $amounts['discount'],
                    'tax_rate' => $orderLine->tax_rate,
                    'tax_amount' => $amounts['tax'],
                    'line_total' => bcadd(bcsub($amounts['gross'], $amounts['discount'], 2), $amounts['tax'], 2),
                    'stock_unit_cost' => $amounts['stock_unit_cost'],
                    'stock_value' => $movement->total_cost,
                    'stock_movement_id' => $movement->getKey(),
                ]);

                $inventoryValue = bcadd($inventoryValue, (string) $movement->total_cost, 2);

                $orderLine->forceFill(['received_quantity' => bcadd((string) $orderLine->received_quantity, $row['quantity'], 4)])->save();
            }

            $journalEntry = $this->postJournal($receipt, $lockedOrder, $inventoryValue, $taxableTotal, $taxTotal, $total);

            if ($journalEntry !== null) {
                $receipt->forceFill(['journal_entry_id' => $journalEntry->getKey()])->save();
            }

            if (bccomp($total, '0', 2) === 1) {
                SupplierLedgerEntry::query()->create([
                    'supplier_id' => $lockedOrder->supplier_id,
                    'entry_date' => $receiptDate->format('Y-m-d'),
                    'entry_type' => 'receipt',
                    'source_type' => 'goods_receipt',
                    'source_id' => $receipt->getKey(),
                    'description' => $receipt->grn_number . ($invoiceNumber !== null ? ' / ' . $invoiceNumber : ''),
                    'credit' => $total,
                    'created_by' => Auth::id() ?? $actor->getKey(),
                ]);
            }

            $allReceived = $orderLines->every(static fn (PurchaseOrderLine $line): bool => bccomp((string) $line->received_quantity, (string) $line->quantity, 4) >= 0);

            $lockedOrder->forceFill([
                'status' => $allReceived ? PurchaseOrderStatus::Received : PurchaseOrderStatus::PartiallyReceived,
            ])->save();

            return $receipt->load('lines');
        });
    }

    /**
     * Keeps the rows that have a quantity and checks each of them against its order line and product.
     *
     * @param  array<int, array<string, mixed>>  $inputRows
     * @param  \Illuminate\Support\Collection<int, PurchaseOrderLine>  $orderLines
     * @return list<array<string, mixed>>
     */
    private function prepareRows(array $inputRows, $orderLines): array
    {
        $rows = [];

        foreach (array_values($inputRows) as $inputRow) {
            $quantityText = trim((string) ($inputRow['quantity'] ?? ''));

            // An empty quantity simply means "nothing arrived for this line".
            if ($quantityText === '') {
                continue;
            }

            if (preg_match(self::QUANTITY_PATTERN, $quantityText) !== 1 || bccomp($quantityText, '0', 4) !== 1) {
                throw BusinessRuleException::translated('receipts.errors.invalid_quantity', ['quantity' => $quantityText]);
            }

            $orderLine = $orderLines->get((int) ($inputRow['purchase_order_line_id'] ?? 0))
                ?? throw BusinessRuleException::translated('receipts.errors.line_missing');

            $product = $orderLine->variant->product;
            $batchNumber = strtoupper(trim((string) ($inputRow['batch_number'] ?? '')));
            $expiryDate = null;

            if ($product->track_batches) {
                if ($batchNumber === '') {
                    throw BusinessRuleException::translated('inventory.errors.batch_required');
                }

                if (preg_match(self::BATCH_PATTERN, $batchNumber) !== 1) {
                    throw BusinessRuleException::translated('inventory.errors.invalid_batch_number');
                }

                if ($product->track_expiry) {
                    $expiryText = trim((string) ($inputRow['expiry_date'] ?? ''));

                    if ($expiryText === '') {
                        throw BusinessRuleException::translated('receipts.errors.expiry_required', ['batch' => $batchNumber]);
                    }

                    $expiryDate = $this->parseDate($expiryText)->format('Y-m-d');
                }
            } else {
                if ($batchNumber !== '') {
                    throw BusinessRuleException::translated('inventory.errors.batch_not_tracked');
                }

                $batchNumber = null;
            }

            $rows[] = [
                'order_line' => $orderLine,
                'product' => $product,
                'quantity' => bcadd($quantityText, '0', 4),
                'batch_number' => $batchNumber,
                'expiry_date' => $expiryDate,
            ];
        }

        if ($rows === []) {
            throw BusinessRuleException::translated('receipts.errors.nothing_to_receive');
        }

        return $rows;
    }

    /**
     * A line can only receive what is still outstanding (ordered minus already received).
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  \Illuminate\Support\Collection<int, PurchaseOrderLine>  $orderLines
     */
    private function assertNotOverReceived(array $rows, $orderLines): void
    {
        $receivingNow = [];

        foreach ($rows as $row) {
            $lineId = $row['order_line']->getKey();
            $receivingNow[$lineId] = bcadd($receivingNow[$lineId] ?? '0', $row['quantity'], 4);
        }

        foreach ($receivingNow as $lineId => $quantity) {
            $orderLine = $orderLines->get($lineId);
            $outstanding = bcsub((string) $orderLine->quantity, (string) $orderLine->received_quantity, 4);

            if (bccomp($quantity, $outstanding, 4) === 1) {
                throw BusinessRuleException::translated('receipts.errors.over_receipt', [
                    'product' => (string) $orderLine->variant->product->name,
                    'outstanding' => $outstanding,
                    'quantity' => $quantity,
                ]);
            }
        }
    }

    /**
     * Amounts for the quantity received: the ordered unit cost, the discount in proportion to the
     * quantity, the VAT on the discounted amount, and the cost the stock is valued at.
     *
     * @param  array<string, mixed>  $row
     * @return array{gross: string, discount: string, tax: string, stock_unit_cost: string}
     */
    private function amountsFor(array $row, PurchaseOrderLine $orderLine): array
    {
        $quantity = $row['quantity'];

        $gross = Decimal::round(bcmul($quantity, (string) $orderLine->unit_cost, 8), 2);
        $discount = Decimal::round(
            bcmul((string) $orderLine->discount_amount, bcdiv($quantity, (string) $orderLine->quantity, 8), 8),
            2
        );

        if (bccomp($discount, $gross, 2) === 1) {
            $discount = $gross;
        }

        $taxable = bcsub($gross, $discount, 2);
        $tax = Decimal::round(bcdiv(bcmul($taxable, (string) $orderLine->tax_rate, 8), '100', 8), 2);

        return [
            'gross' => $gross,
            'discount' => $discount,
            'tax' => $tax,
            'stock_unit_cost' => Decimal::round(bcdiv($taxable, $quantity, 8), 4),
        ];
    }

    /**
     * Dr Inventory (what the stock is valued at), Dr Input VAT, Cr Accounts Payable (the amount owed).
     * A rounding difference between the invoice and the stock valuation goes to Inventory adjustments,
     * so the books always balance and the inventory account equals the stock ledger.
     */
    private function postJournal(GoodsReceipt $receipt, PurchaseOrder $order, string $inventoryValue, string $taxableTotal, string $taxTotal, string $total): ?JournalEntry
    {
        if (bccomp($total, '0', 2) !== 1 && bccomp($inventoryValue, '0', 2) !== 1) {
            return null;
        }

        $difference = bcsub($taxableTotal, $inventoryValue, 2);
        $lines = [];

        if (bccomp($inventoryValue, '0', 2) === 1) {
            $lines[] = JournalLineDraft::debit($this->accountRegistry->id(SystemAccount::Inventory), $inventoryValue);
        }

        if (bccomp($taxTotal, '0', 2) === 1) {
            $lines[] = JournalLineDraft::debit($this->accountRegistry->id(SystemAccount::InputVat), $taxTotal);
        }

        if (bccomp($difference, '0', 2) === 1) {
            $lines[] = JournalLineDraft::debit($this->accountRegistry->id(SystemAccount::InventoryAdjustments), $difference);
        } elseif (bccomp($difference, '0', 2) === -1) {
            $lines[] = JournalLineDraft::credit($this->accountRegistry->id(SystemAccount::InventoryAdjustments), ltrim($difference, '-'));
        }

        if (bccomp($total, '0', 2) === 1) {
            $lines[] = JournalLineDraft::credit($this->accountRegistry->id(SystemAccount::AccountsPayable), $total);
        }

        return $this->journalService->post(new JournalDraft(
            CarbonImmutable::parse($receipt->receipt_date->format('Y-m-d')),
            __('receipts.journal_description', ['number' => $receipt->grn_number, 'order' => $order->po_number]),
            $lines,
            $receipt->branch_id === null ? null : (int) $receipt->branch_id,
            'goods_receipt',
            (int) $receipt->getKey(),
            'received',
        ));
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
     * Numbers are per branch and year: GRN-<branch code or HO>-<year>-000001.
     */
    private function nextNumber(?int $branchId, CarbonImmutable $receiptDate): string
    {
        $branchCode = $branchId !== null
            ? (string) (Branch::withTrashed()->whereKey($branchId)->value('code') ?? 'BR' . $branchId)
            : 'HO';
        $year = $receiptDate->format('Y');

        return $this->documentNumbers->next("goods_receipt:{$branchCode}:{$year}", "GRN-{$branchCode}-{$year}-");
    }
}
