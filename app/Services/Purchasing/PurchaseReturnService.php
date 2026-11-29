<?php

declare(strict_types=1);

namespace App\Services\Purchasing;

use App\Enums\JournalEntryStatus;
use App\Enums\StockMovementType;
use App\Enums\SystemAccount;
use App\Exceptions\BusinessRuleException;
use App\Models\Branch;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Models\JournalEntry;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnLine;
use App\Models\SupplierLedgerEntry;
use App\Models\User;
use App\Services\Accounting\AccountRegistry;
use App\Services\Accounting\DocumentNumberService;
use App\Services\Accounting\JournalService;
use App\Services\Inventory\StockService;
use App\Support\Accounting\JournalDraft;
use App\Support\Accounting\JournalLineDraft;
use App\Support\Inventory\StockChange;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Returning goods to a supplier.
 *
 * Creating a return only records it (and reserves the quantity, so the same goods cannot be returned twice).
 * Approving it, by another person, does everything in ONE transaction:
 *  - takes the stock out of the same batch it came in (at the warehouse's average cost);
 *  - posts the entry: Accounts Payable (the credit note) against Inventory and Input VAT, with any
 *    difference between the credit note and the stock cost going to Inventory adjustments;
 *  - lowers what we owe the supplier.
 */
final class PurchaseReturnService
{
    private const QUANTITY_PATTERN = '/^\d{1,10}(\.\d{1,4})?$/';

    public function __construct(
        private readonly StockService $stockService,
        private readonly JournalService $journalService,
        private readonly AccountRegistry $accountRegistry,
        private readonly DocumentNumberService $documentNumbers,
    ) {
    }

    /**
     * The lines of a receipt with how much of each can still be returned (received minus every pending
     * or posted return).
     *
     * @return Collection<int, array{line: GoodsReceiptLine, returned: string, remaining: string}>
     */
    public function returnableLines(GoodsReceipt $receipt): Collection
    {
        $lines = GoodsReceiptLine::query()
            ->with(['variant.product.unit', 'batch'])
            ->where('goods_receipt_id', $receipt->getKey())
            ->orderBy('line_number')
            ->get();

        $returned = $this->returnedTotals($lines->pluck('id')->all());

        return $lines->map(static fn (GoodsReceiptLine $line): array => [
            'line' => $line,
            'returned' => $returned[$line->getKey()]['quantity'] ?? '0.0000',
            'remaining' => bcsub((string) $line->quantity, $returned[$line->getKey()]['quantity'] ?? '0', 4),
        ]);
    }

    /**
     * @param  array{return_date: string, reason: string, notes?: string|null, lines: array<int, array<string, mixed>>}  $data
     */
    public function create(GoodsReceipt $receipt, array $data, User $creator): PurchaseReturn
    {
        $returnDate = $this->parseDate((string) ($data['return_date'] ?? ''));

        if ($returnDate->isAfter(CarbonImmutable::today())) {
            throw BusinessRuleException::translated('returns.errors.future_date');
        }

        if ($returnDate->startOfDay()->lt($receipt->receipt_date->startOfDay())) {
            throw BusinessRuleException::translated('returns.errors.before_receipt');
        }

        $reason = trim((string) ($data['reason'] ?? ''));

        if ($reason === '') {
            throw BusinessRuleException::translated('returns.errors.reason_required');
        }

        $notes = isset($data['notes']) && trim((string) $data['notes']) !== '' ? mb_substr(trim((string) $data['notes']), 0, 500) : null;

        return DB::transaction(function () use ($receipt, $data, $creator, $returnDate, $reason, $notes): PurchaseReturn {
            // Locked, so two people cannot return the same goods at the same moment.
            $receiptLines = GoodsReceiptLine::query()
                ->where('goods_receipt_id', $receipt->getKey())
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $returned = $this->returnedTotals($receiptLines->keys()->all());
            $rows = $this->prepareRows((array) ($data['lines'] ?? []), $receiptLines, $returned);

            $taxableTotal = $taxTotal = '0.00';

            foreach ($rows as $index => $row) {
                $rows[$index]['amounts'] = $this->amountsFor($row['line'], $row['quantity'], $returned[$row['line']->getKey()] ?? []);
                $taxableTotal = bcadd($taxableTotal, $rows[$index]['amounts']['taxable'], 2);
                $taxTotal = bcadd($taxTotal, $rows[$index]['amounts']['tax'], 2);
            }

            $return = new PurchaseReturn();
            $return->fill([
                'return_number' => $this->nextNumber($receipt->branch_id === null ? null : (int) $receipt->branch_id, $returnDate),
                'goods_receipt_id' => $receipt->getKey(),
                'supplier_id' => $receipt->supplier_id,
                'warehouse_id' => $receipt->warehouse_id,
                'branch_id' => $receipt->branch_id,
                'return_date' => $returnDate->format('Y-m-d'),
                'reason' => mb_substr($reason, 0, 255),
                'notes' => $notes,
                'subtotal' => $taxableTotal,
                'tax_total' => $taxTotal,
                'total' => bcadd($taxableTotal, $taxTotal, 2),
            ]);
            $return->forceFill([
                'status' => JournalEntryStatus::Pending,
                'created_by' => $creator->getKey(),
            ])->save();

            foreach ($rows as $index => $row) {
                PurchaseReturnLine::query()->create([
                    'purchase_return_id' => $return->getKey(),
                    'goods_receipt_line_id' => $row['line']->getKey(),
                    'variant_id' => $row['line']->variant_id,
                    'batch_id' => $row['line']->batch_id,
                    'line_number' => $index + 1,
                    'quantity' => $row['quantity'],
                    'taxable_amount' => $row['amounts']['taxable'],
                    'tax_rate' => $row['line']->tax_rate,
                    'tax_amount' => $row['amounts']['tax'],
                    'line_total' => bcadd($row['amounts']['taxable'], $row['amounts']['tax'], 2),
                ]);
            }

            return $return->load('lines');
        });
    }

    public function approve(PurchaseReturn $return, User $approver): PurchaseReturn
    {
        return DB::transaction(function () use ($return, $approver): PurchaseReturn {
            $locked = PurchaseReturn::withoutBranchScope()->lockForUpdate()->findOrFail($return->getKey());

            if ($locked->status !== JournalEntryStatus::Pending) {
                throw BusinessRuleException::translated('accounting.errors.not_pending');
            }

            // Maker-checker: nobody approves their own return (a super administrator excepted).
            if ((int) $locked->created_by === (int) $approver->getKey() && ! $approver->isSuperAdmin()) {
                throw BusinessRuleException::translated('accounting.errors.self_approval');
            }

            $locked->load('lines');

            // A fixed order (variant, batch) keeps concurrent documents from locking each other.
            $lines = $locked->lines->sortBy(static fn (PurchaseReturnLine $line): string => str_pad((string) $line->variant_id, 12, '0', STR_PAD_LEFT) . '|' . str_pad((string) ($line->batch_id ?? 0), 12, '0', STR_PAD_LEFT))->values();

            $stockValue = '0.00';

            foreach ($lines as $line) {
                // Goods go back from the batch they came in with, at the warehouse's average cost.
                $movement = $this->stockService->apply(new StockChange(
                    (int) $locked->warehouse_id,
                    (int) $line->variant_id,
                    StockMovementType::PurchaseReturn,
                    '-' . (string) $line->quantity,
                    $line->batch_id === null ? null : (int) $line->batch_id,
                    null,
                    'purchase_return',
                    (int) $locked->getKey(),
                    null,
                    now(),
                ));

                $value = ltrim((string) $movement->total_cost, '-');

                $line->forceFill(['stock_movement_id' => $movement->getKey(), 'stock_value' => $value])->save();
                $stockValue = bcadd($stockValue, $value, 2);
            }

            $journalEntry = $this->postJournal($locked, $stockValue);

            SupplierLedgerEntry::query()->create([
                'supplier_id' => $locked->supplier_id,
                'entry_date' => $locked->return_date->format('Y-m-d'),
                'entry_type' => 'return',
                'source_type' => 'purchase_return',
                'source_id' => $locked->getKey(),
                'description' => $locked->return_number,
                'debit' => $locked->total,
                'created_by' => Auth::id() ?? $approver->getKey(),
            ]);

            $locked->forceFill([
                'status' => JournalEntryStatus::Posted,
                'reviewed_by' => $approver->getKey(),
                'reviewed_at' => now(),
                'journal_entry_id' => $journalEntry?->getKey(),
            ])->save();

            return $locked;
        });
    }

    public function reject(PurchaseReturn $return, User $reviewer, string $reason): PurchaseReturn
    {
        return DB::transaction(function () use ($return, $reviewer, $reason): PurchaseReturn {
            $locked = PurchaseReturn::withoutBranchScope()->lockForUpdate()->findOrFail($return->getKey());

            if ($locked->status !== JournalEntryStatus::Pending) {
                throw BusinessRuleException::translated('accounting.errors.not_pending');
            }

            // A rejected return stops reserving its quantity, so the goods can be returned in a new one.
            $locked->forceFill([
                'status' => JournalEntryStatus::Rejected,
                'reviewed_by' => $reviewer->getKey(),
                'reviewed_at' => now(),
                'rejection_reason' => mb_substr($reason, 0, 255),
            ])->save();

            return $locked;
        });
    }

    /**
     * Dr Accounts Payable (the credit note); Cr Inventory (what the stock was worth) and Input VAT.
     * The difference between the credit before VAT and the stock cost goes to Inventory adjustments.
     */
    private function postJournal(PurchaseReturn $return, string $stockValue): ?JournalEntry
    {
        if (bccomp((string) $return->total, '0', 2) !== 1 && bccomp($stockValue, '0', 2) !== 1) {
            return null;
        }

        $difference = bcsub((string) $return->subtotal, $stockValue, 2);
        $lines = [];

        if (bccomp((string) $return->total, '0', 2) === 1) {
            $lines[] = JournalLineDraft::debit($this->accountRegistry->id(SystemAccount::AccountsPayable), (string) $return->total);
        }

        if (bccomp($difference, '0', 2) === -1) {
            $lines[] = JournalLineDraft::debit($this->accountRegistry->id(SystemAccount::InventoryAdjustments), ltrim($difference, '-'));
        }

        if (bccomp($stockValue, '0', 2) === 1) {
            $lines[] = JournalLineDraft::credit($this->accountRegistry->id(SystemAccount::Inventory), $stockValue);
        }

        if (bccomp((string) $return->tax_total, '0', 2) === 1) {
            $lines[] = JournalLineDraft::credit($this->accountRegistry->id(SystemAccount::InputVat), (string) $return->tax_total);
        }

        if (bccomp($difference, '0', 2) === 1) {
            $lines[] = JournalLineDraft::credit($this->accountRegistry->id(SystemAccount::InventoryAdjustments), $difference);
        }

        return $this->journalService->post(new JournalDraft(
            CarbonImmutable::parse($return->return_date->format('Y-m-d')),
            __('returns.journal_description', ['number' => $return->return_number]),
            $lines,
            $return->branch_id === null ? null : (int) $return->branch_id,
            'purchase_return',
            (int) $return->getKey(),
            'approved',
        ));
    }

    /**
     * Keeps the rows that have a quantity and checks each against what can still be returned.
     *
     * @param  array<int, array<string, mixed>>  $inputRows
     * @param  Collection<int, GoodsReceiptLine>  $receiptLines
     * @param  array<int, array{quantity: string, taxable: string, tax: string}>  $returned
     * @return list<array{line: GoodsReceiptLine, quantity: string}>
     */
    private function prepareRows(array $inputRows, Collection $receiptLines, array $returned): array
    {
        $rows = [];
        $requestedByLine = [];

        foreach (array_values($inputRows) as $inputRow) {
            $quantityText = trim((string) ($inputRow['quantity'] ?? ''));

            // An empty quantity simply means "not returned".
            if ($quantityText === '') {
                continue;
            }

            if (preg_match(self::QUANTITY_PATTERN, $quantityText) !== 1 || bccomp($quantityText, '0', 4) !== 1) {
                throw BusinessRuleException::translated('returns.errors.invalid_quantity', ['quantity' => $quantityText]);
            }

            $line = $receiptLines->get((int) ($inputRow['goods_receipt_line_id'] ?? 0))
                ?? throw BusinessRuleException::translated('returns.errors.line_missing');

            $quantity = bcadd($quantityText, '0', 4);
            $requestedByLine[$line->getKey()] = bcadd($requestedByLine[$line->getKey()] ?? '0', $quantity, 4);

            $remaining = bcsub((string) $line->quantity, $returned[$line->getKey()]['quantity'] ?? '0', 4);

            if (bccomp($requestedByLine[$line->getKey()], $remaining, 4) === 1) {
                throw BusinessRuleException::translated('returns.errors.over_return', [
                    'product' => (string) $line->variant->product->name,
                    'remaining' => $remaining,
                    'quantity' => $requestedByLine[$line->getKey()],
                ]);
            }

            $rows[] = ['line' => $line, 'quantity' => $quantity];
        }

        if ($rows === []) {
            throw BusinessRuleException::translated('returns.errors.nothing_to_return');
        }

        return $rows;
    }

    /**
     * The credit for a quantity: its share of the receipt line (after discount) and of its VAT.
     * Returning everything that is left takes exactly the remainder, so no cent is lost to rounding.
     *
     * @param  array{quantity?: string, taxable?: string, tax?: string}  $alreadyReturned
     * @return array{taxable: string, tax: string}
     */
    private function amountsFor(GoodsReceiptLine $line, string $quantity, array $alreadyReturned): array
    {
        $lineTaxable = bcsub((string) $line->gross_amount, (string) $line->discount_amount, 2);
        $returnedQuantity = $alreadyReturned['quantity'] ?? '0';
        $remaining = bcsub((string) $line->quantity, $returnedQuantity, 4);

        if (bccomp($quantity, $remaining, 4) === 0) {
            return [
                'taxable' => bcsub($lineTaxable, $alreadyReturned['taxable'] ?? '0', 2),
                'tax' => bcsub((string) $line->tax_amount, $alreadyReturned['tax'] ?? '0', 2),
            ];
        }

        $taxable = Decimal::round(bcmul($lineTaxable, bcdiv($quantity, (string) $line->quantity, 8), 8), 2);

        return [
            'taxable' => $taxable,
            'tax' => Decimal::round(bcdiv(bcmul($taxable, (string) $line->tax_rate, 8), '100', 8), 2),
        ];
    }

    /**
     * Quantity and credit already used by pending or posted returns, per receipt line.
     *
     * @param  list<int>  $receiptLineIds
     * @return array<int, array{quantity: string, taxable: string, tax: string}>
     */
    private function returnedTotals(array $receiptLineIds): array
    {
        if ($receiptLineIds === []) {
            return [];
        }

        $totals = [];

        $rows = DB::table('purchase_return_lines as l')
            ->join('purchase_returns as r', 'r.id', '=', 'l.purchase_return_id')
            ->whereIn('l.goods_receipt_line_id', $receiptLineIds)
            ->whereIn('r.status', [JournalEntryStatus::Pending->value, JournalEntryStatus::Posted->value])
            ->groupBy('l.goods_receipt_line_id')
            ->selectRaw('l.goods_receipt_line_id as line_id, SUM(l.quantity) as quantity, SUM(l.taxable_amount) as taxable, SUM(l.tax_amount) as tax')
            ->get();

        foreach ($rows as $row) {
            $totals[(int) $row->line_id] = [
                'quantity' => bcadd((string) $row->quantity, '0', 4),
                'taxable' => bcadd((string) $row->taxable, '0', 2),
                'tax' => bcadd((string) $row->tax, '0', 2),
            ];
        }

        return $totals;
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
     * Numbers are per branch and year: PRN-<branch code or HO>-<year>-000001.
     */
    private function nextNumber(?int $branchId, CarbonImmutable $returnDate): string
    {
        $branchCode = $branchId !== null
            ? (string) (Branch::withTrashed()->whereKey($branchId)->value('code') ?? 'BR' . $branchId)
            : 'HO';
        $year = $returnDate->format('Y');

        return $this->documentNumbers->next("purchase_return:{$branchCode}:{$year}", "PRN-{$branchCode}-{$year}-");
    }
}
