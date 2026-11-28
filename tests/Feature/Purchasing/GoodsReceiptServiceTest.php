<?php

declare(strict_types=1);

use App\Enums\AccountType;
use App\Enums\PurchaseOrderStatus;
use App\Enums\RoleName;
use App\Enums\StockMovementType;
use App\Exceptions\BranchAccessDeniedException;
use App\Exceptions\BusinessRuleException;
use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\Branch;
use App\Models\GoodsReceipt;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\StockBatch;
use App\Models\StockCost;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\Warehouse;
use App\Services\Accounting\FiscalCalendarService;
use App\Services\Purchasing\GoodsReceiptService;
use App\Services\Purchasing\PurchaseOrderService;
use App\Services\Purchasing\SupplierBalanceService;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    seedRbac();
});

/**
 * The fiscal year 2026 and the system accounts a goods receipt posts to.
 *
 * @return array{inventory: Account, vat: Account, payable: Account, adjustments: Account}
 */
function receiptLedger(): array
{
    app(FiscalCalendarService::class)->createFiscalYear('FY 2026', CarbonImmutable::parse('2026-01-01'));

    $make = static function (string $code, AccountType $type, string $systemKey): Account {
        $account = Account::factory()->create(['code' => $code, 'type' => $type]);
        $account->forceFill(['system_key' => $systemKey])->save();

        return $account;
    };

    return [
        'inventory' => $make('1150', AccountType::Asset, 'inventory'),
        'vat' => $make('1160', AccountType::Asset, 'input_vat'),
        'payable' => $make('2110', AccountType::Liability, 'accounts_payable'),
        'adjustments' => $make('5200', AccountType::Expense, 'inventory_adjustments'),
    ];
}

/**
 * @param  array<string, mixed>  $productAttributes
 * @return array{branch: Branch, warehouse: Warehouse, supplier: Supplier, variant: App\Models\ProductVariant}
 */
function receiptWorld(array $productAttributes = []): array
{
    $branch = Branch::factory()->create();

    return [
        'branch' => $branch,
        'warehouse' => Warehouse::factory()->create(['branch_id' => $branch->id]),
        'supplier' => Supplier::factory()->create(['payment_terms_days' => 30]),
        'variant' => Product::factory()->create($productAttributes)->defaultVariant,
    ];
}

/**
 * An approved purchase order of the given lines (each: variant, quantity, unit cost, optional discount and VAT rate).
 *
 * @param  array<int, array<string, mixed>>  $lines
 */
function approvedOrder(array $world, array $lines, bool $approve = true): PurchaseOrder
{
    $service = app(PurchaseOrderService::class);
    $order = $service->create([
        'supplier_id' => $world['supplier']->id,
        'warehouse_id' => $world['warehouse']->id,
        'order_date' => '2026-03-10',
        'lines' => $lines,
    ], createStaffWithRole(RoleName::InventoryManager));

    return $approve ? $service->approve($order, createStaffWithRole(RoleName::InventoryManager)) : $order;
}

/**
 * @param  array<int, array<string, mixed>>  $rows
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function receiptData(array $rows, array $overrides = []): array
{
    return array_merge([
        'receipt_date' => '2026-03-15',
        'supplier_invoice_number' => 'INV-100',
        'supplier_invoice_date' => '2026-03-14',
        'notes' => 'Delivered by van',
        'lines' => $rows,
    ], $overrides);
}

/**
 * @return array<int, array{debit: string, credit: string}>
 */
function receiptJournalTotals(JournalEntry $entry): array
{
    $totals = [];

    foreach ($entry->lines as $line) {
        $totals[$line->account_id]['debit'] = bcadd($totals[$line->account_id]['debit'] ?? '0', (string) $line->debit, 2);
        $totals[$line->account_id]['credit'] = bcadd($totals[$line->account_id]['credit'] ?? '0', (string) $line->credit, 2);
    }

    return $totals;
}

/**
 * Builds the failing receipt of a named scenario: returns [order, data] (datasets hold names, not closures).
 *
 * @return array{0: PurchaseOrder, 1: array<string, mixed>}
 */
function invalidReceipt(string $scenario): array
{
    $world = receiptWorld();
    $tracked = Product::factory()->create(['track_batches' => true, 'track_expiry' => true])->defaultVariant;
    $order = approvedOrder($world, [['variant_id' => $world['variant']->id, 'quantity' => '10', 'unit_cost' => '5']]);
    $lineId = $order->lines[0]->id;
    $row = ['purchase_order_line_id' => $lineId, 'quantity' => '5'];

    return match ($scenario) {
        'a pending order' => [approvedOrder($world, [['variant_id' => $world['variant']->id, 'quantity' => '10', 'unit_cost' => '5']], false), receiptData([$row])],
        'a rejected order' => (function () use ($world): array {
            $pending = approvedOrder($world, [['variant_id' => $world['variant']->id, 'quantity' => '10', 'unit_cost' => '5']], false);
            app(PurchaseOrderService::class)->reject($pending, createStaffWithRole(RoleName::InventoryManager), 'No');

            return [$pending, receiptData([['purchase_order_line_id' => $pending->lines[0]->id, 'quantity' => '5']])];
        })(),
        'a cancelled order' => (function () use ($order, $row): array {
            app(PurchaseOrderService::class)->cancel($order, createStaffWithRole(RoleName::InventoryManager), 'No');

            return [$order, receiptData([$row])];
        })(),
        'a future receipt date' => [$order, receiptData([$row], ['receipt_date' => CarbonImmutable::today()->addDay()->format('Y-m-d')])],
        'a receipt before the order date' => [$order, receiptData([$row], ['receipt_date' => '2026-03-01'])],
        'an impossible date' => [$order, receiptData([$row], ['receipt_date' => '2026-02-31'])],
        'a future invoice date' => [$order, receiptData([$row], ['supplier_invoice_date' => CarbonImmutable::today()->addDay()->format('Y-m-d')])],
        'no rows' => [$order, receiptData([])],
        'only empty quantities' => [$order, receiptData([['purchase_order_line_id' => $lineId, 'quantity' => '']])],
        'zero quantity' => [$order, receiptData([[...$row, 'quantity' => '0']])],
        'text quantity' => [$order, receiptData([[...$row, 'quantity' => 'five']])],
        'more than outstanding' => [$order, receiptData([[...$row, 'quantity' => '10.0001']])],
        'a line of another order' => [$order, receiptData([['purchase_order_line_id' => approvedOrder($world, [['variant_id' => $world['variant']->id, 'quantity' => '1', 'unit_cost' => '5']])->lines[0]->id, 'quantity' => '1']])],
        'a batch for a plain product' => [$order, receiptData([[...$row, 'batch_number' => 'B1']])],
        'a batch product without a batch' => (function () use ($world, $tracked): array {
            $batchOrder = approvedOrder($world, [['variant_id' => $tracked->id, 'quantity' => '10', 'unit_cost' => '5']]);

            return [$batchOrder, receiptData([['purchase_order_line_id' => $batchOrder->lines[0]->id, 'quantity' => '5']])];
        })(),
        'a batch product without an expiry date' => (function () use ($world, $tracked): array {
            $batchOrder = approvedOrder($world, [['variant_id' => $tracked->id, 'quantity' => '10', 'unit_cost' => '5']]);

            return [$batchOrder, receiptData([['purchase_order_line_id' => $batchOrder->lines[0]->id, 'quantity' => '5', 'batch_number' => 'B1']])];
        })(),
        'an already expired batch' => (function () use ($world, $tracked): array {
            $batchOrder = approvedOrder($world, [['variant_id' => $tracked->id, 'quantity' => '10', 'unit_cost' => '5']]);

            return [$batchOrder, receiptData([['purchase_order_line_id' => $batchOrder->lines[0]->id, 'quantity' => '5', 'batch_number' => 'OLD', 'expiry_date' => CarbonImmutable::today()->subDay()->format('Y-m-d')]])];
        })(),
    };
}

it('receives a whole order: stock at the discounted cost, accounting entry and supplier debt', function (): void {
    $accounts = receiptLedger();
    $world = receiptWorld();
    $order = approvedOrder($world, [
        // 1000.00 - 50.00 discount = 950.00; 15% VAT = 142.50; total 1092.50.
        ['variant_id' => $world['variant']->id, 'quantity' => '10', 'unit_cost' => '100', 'discount_amount' => '50', 'tax_rate' => '15'],
    ]);
    $receiver = createStaffWithRole(RoleName::InventoryManager);

    $receipt = app(GoodsReceiptService::class)->receive($order, receiptData([
        ['purchase_order_line_id' => $order->lines[0]->id, 'quantity' => '10'],
    ]), $receiver);

    expect($receipt->grn_number)->toMatch('/^GRN-.+-2026-000001$/');
    expect($receipt->created_by)->toEqual($receiver->id);
    expect($receipt->branch_id)->toEqual($world['branch']->id);
    expect($receipt->due_date->format('Y-m-d'))->toBe('2026-04-13');
    expect($receipt->subtotal)->toBe('1000.00');
    expect($receipt->discount_total)->toBe('50.00');
    expect($receipt->tax_total)->toBe('142.50');
    expect($receipt->total)->toBe('1092.50');
    expect($receipt->lines)->toHaveCount(1);
    expect($receipt->lines[0]->stock_unit_cost)->toBe('95.0000');
    expect($receipt->lines[0]->stock_value)->toBe('950.00');

    // Stock, cost and ledger.
    expect(StockLevel::withoutBranchScope()->firstOrFail()->quantity)->toBe('10.0000');
    expect(StockCost::query()->firstOrFail()->average_cost)->toBe('95.0000');

    $movement = StockMovement::withoutBranchScope()->firstOrFail();

    expect($movement->movement_type)->toBe(StockMovementType::PurchaseReceipt);
    expect($movement->source_type)->toBe('goods_receipt');
    expect($movement->source_id)->toEqual($receipt->id);
    expect($movement->total_cost)->toBe('950.00');

    // The order is complete.
    expect(PurchaseOrder::withoutBranchScope()->findOrFail($order->id)->status)->toBe(PurchaseOrderStatus::Received);
    expect($order->lines()->firstOrFail()->received_quantity)->toBe('10.0000');

    // Accounts: Dr Inventory 950 + Dr Input VAT 142.50, Cr Accounts Payable 1092.50.
    $entry = JournalEntry::withoutBranchScope()->with('lines')->findOrFail($receipt->journal_entry_id);
    $totals = receiptJournalTotals($entry);

    expect($entry->source_type)->toBe('goods_receipt');
    expect($entry->branch_id)->toEqual($world['branch']->id);
    expect($totals[$accounts['inventory']->id])->toBe(['debit' => '950.00', 'credit' => '0.00']);
    expect($totals[$accounts['vat']->id])->toBe(['debit' => '142.50', 'credit' => '0.00']);
    expect($totals[$accounts['payable']->id])->toBe(['debit' => '0.00', 'credit' => '1092.50']);
    expect($totals)->toHaveCount(3);

    // What we owe the supplier.
    expect(SupplierLedgerEntry::query()->firstOrFail()->credit)->toBe('1092.50');
    expect(app(SupplierBalanceService::class)->balance($world['supplier']->id))->toBe('1092.50');
});

it('receives an order in several deliveries', function (): void {
    receiptLedger();
    $world = receiptWorld();
    $order = approvedOrder($world, [['variant_id' => $world['variant']->id, 'quantity' => '10', 'unit_cost' => '100', 'discount_amount' => '50', 'tax_rate' => '15']]);
    $service = app(GoodsReceiptService::class);
    $receiver = createStaffWithRole(RoleName::InventoryManager);
    $lineId = $order->lines[0]->id;

    $first = $service->receive($order, receiptData([['purchase_order_line_id' => $lineId, 'quantity' => '4']], ['supplier_invoice_number' => 'INV-1']), $receiver);

    // 4 x 100 = 400.00, discount 50 x 4/10 = 20.00, VAT 15% of 380.00 = 57.00.
    expect($first->total)->toBe('437.00');
    expect(PurchaseOrder::withoutBranchScope()->findOrFail($order->id)->status)->toBe(PurchaseOrderStatus::PartiallyReceived);
    expect($order->lines()->firstOrFail()->received_quantity)->toBe('4.0000');

    $second = $service->receive($order, receiptData([['purchase_order_line_id' => $lineId, 'quantity' => '6']], ['supplier_invoice_number' => 'INV-2']), $receiver);

    expect($second->grn_number)->toEndWith('000002');
    expect(PurchaseOrder::withoutBranchScope()->findOrFail($order->id)->status)->toBe(PurchaseOrderStatus::Received);
    expect(StockLevel::withoutBranchScope()->firstOrFail()->quantity)->toBe('10.0000');
    expect(StockCost::query()->firstOrFail()->average_cost)->toBe('95.0000');
    expect(SupplierLedgerEntry::query()->count())->toBe(2);
    expect(app(SupplierBalanceService::class)->balance($world['supplier']->id))->toBe(bcadd($first->total, $second->total, 2));

    // Nothing is outstanding any more.
    expect(fn () => $service->receive($order, receiptData([['purchase_order_line_id' => $lineId, 'quantity' => '1']], ['supplier_invoice_number' => 'INV-3']), $receiver))
        ->toThrow(BusinessRuleException::class);
});

it('moves the average cost when the receipts have different costs', function (): void {
    receiptLedger();
    $world = receiptWorld();
    $service = app(GoodsReceiptService::class);
    $receiver = createStaffWithRole(RoleName::InventoryManager);

    $cheap = approvedOrder($world, [['variant_id' => $world['variant']->id, 'quantity' => '10', 'unit_cost' => '100']]);
    $dear = approvedOrder($world, [['variant_id' => $world['variant']->id, 'quantity' => '10', 'unit_cost' => '200']]);

    $service->receive($cheap, receiptData([['purchase_order_line_id' => $cheap->lines[0]->id, 'quantity' => '10']], ['supplier_invoice_number' => 'A']), $receiver);
    $service->receive($dear, receiptData([['purchase_order_line_id' => $dear->lines[0]->id, 'quantity' => '10']], ['supplier_invoice_number' => 'B']), $receiver);

    expect(StockCost::query()->firstOrFail()->average_cost)->toBe('150.0000');
    expect(StockLevel::withoutBranchScope()->firstOrFail()->quantity)->toBe('20.0000');
});

it('books a rounding difference between the invoice and the stock value to inventory adjustments', function (): void {
    $accounts = receiptLedger();
    $world = receiptWorld();
    // 300 x 0.0034 = 1.02, discount 0.01 -> taxable 1.01; the stock is valued at 0.0034 x 300 = 1.02.
    $order = approvedOrder($world, [['variant_id' => $world['variant']->id, 'quantity' => '300', 'unit_cost' => '0.0034', 'discount_amount' => '0.01', 'tax_rate' => '0']]);

    $receipt = app(GoodsReceiptService::class)->receive($order, receiptData([
        ['purchase_order_line_id' => $order->lines[0]->id, 'quantity' => '300'],
    ]), createStaffWithRole(RoleName::InventoryManager));

    $totals = receiptJournalTotals(JournalEntry::withoutBranchScope()->with('lines')->findOrFail($receipt->journal_entry_id));

    expect($receipt->total)->toBe('1.01');
    expect($receipt->lines[0]->stock_value)->toBe('1.02');
    expect($totals[$accounts['inventory']->id])->toBe(['debit' => '1.02', 'credit' => '0.00']);
    expect($totals[$accounts['adjustments']->id])->toBe(['debit' => '0.00', 'credit' => '0.01']);
    expect($totals[$accounts['payable']->id])->toBe(['debit' => '0.00', 'credit' => '1.01']);
});

it('receives batch products in several batches with their expiry dates', function (): void {
    receiptLedger();
    $world = receiptWorld(['track_batches' => true, 'track_expiry' => true]);
    $order = approvedOrder($world, [['variant_id' => $world['variant']->id, 'quantity' => '10', 'unit_cost' => '20']]);
    $lineId = $order->lines[0]->id;
    $early = CarbonImmutable::today()->addDays(90)->format('Y-m-d');
    $late = CarbonImmutable::today()->addDays(365)->format('Y-m-d');

    $receipt = app(GoodsReceiptService::class)->receive($order, receiptData([
        ['purchase_order_line_id' => $lineId, 'quantity' => '6', 'batch_number' => 'lot-a', 'expiry_date' => $early],
        ['purchase_order_line_id' => $lineId, 'quantity' => '4', 'batch_number' => 'lot-b', 'expiry_date' => $late],
    ]), createStaffWithRole(RoleName::InventoryManager));

    expect($receipt->lines)->toHaveCount(2);
    expect(StockBatch::query()->pluck('batch_number')->sort()->values()->all())->toBe(['LOT-A', 'LOT-B']);
    expect(StockLevel::withoutBranchScope()->count())->toBe(2);
    expect(StockLevel::withoutBranchScope()->whereHas('batch', fn ($query) => $query->where('batch_number', 'LOT-A'))->firstOrFail()->quantity)->toBe('6.0000');

    // The two rows together may not exceed the outstanding quantity.
    expect($order->lines()->firstOrFail()->received_quantity)->toBe('10.0000');
});

it('rejects invalid receipts and changes nothing', function (string $scenario): void {
    receiptLedger();
    [$order, $data] = invalidReceipt($scenario);

    expect(fn () => app(GoodsReceiptService::class)->receive($order, $data, createStaffWithRole(RoleName::InventoryManager)))
        ->toThrow(BusinessRuleException::class);

    expect(GoodsReceipt::withoutBranchScope()->count())->toBe(0);
    expect(StockLevel::withoutBranchScope()->count())->toBe(0);
    expect(StockMovement::withoutBranchScope()->count())->toBe(0);
    expect(SupplierLedgerEntry::query()->count())->toBe(0);
    expect(JournalEntry::withoutBranchScope()->count())->toBe(0);
    expect(App\Models\PurchaseOrderLine::query()->where('received_quantity', '>', 0)->count())->toBe(0);
})->with([
    'a pending order',
    'a rejected order',
    'a cancelled order',
    'a future receipt date',
    'a receipt before the order date',
    'an impossible date',
    'a future invoice date',
    'no rows',
    'only empty quantities',
    'zero quantity',
    'text quantity',
    'more than outstanding',
    'a line of another order',
    'a batch for a plain product',
    'a batch product without a batch',
    'a batch product without an expiry date',
    'an already expired batch',
]);

it('books each supplier invoice only once', function (): void {
    receiptLedger();
    $world = receiptWorld();
    $order = approvedOrder($world, [['variant_id' => $world['variant']->id, 'quantity' => '10', 'unit_cost' => '5']]);
    $service = app(GoodsReceiptService::class);
    $receiver = createStaffWithRole(RoleName::InventoryManager);
    $lineId = $order->lines[0]->id;

    $service->receive($order, receiptData([['purchase_order_line_id' => $lineId, 'quantity' => '4']], ['supplier_invoice_number' => 'INV-77']), $receiver);

    expect(fn () => $service->receive($order, receiptData([['purchase_order_line_id' => $lineId, 'quantity' => '4']], ['supplier_invoice_number' => 'INV-77']), $receiver))
        ->toThrow(BusinessRuleException::class);

    // Another supplier may use the same invoice number; a receipt without an invoice number is always fine.
    $service->receive($order, receiptData([['purchase_order_line_id' => $lineId, 'quantity' => '4']], ['supplier_invoice_number' => '']), $receiver);

    expect(GoodsReceipt::withoutBranchScope()->count())->toBe(2);
});

it('saves nothing when the accounting period is closed', function (): void {
    receiptLedger();
    $world = receiptWorld();
    $order = approvedOrder($world, [['variant_id' => $world['variant']->id, 'quantity' => '10', 'unit_cost' => '5']]);

    app(FiscalCalendarService::class)->closePeriod(
        AccountingPeriod::query()->where('name', '2026-03')->firstOrFail(),
        createHeadOfficeAdmin()
    );

    expect(fn () => app(GoodsReceiptService::class)->receive($order, receiptData([
        ['purchase_order_line_id' => $order->lines[0]->id, 'quantity' => '10'],
    ]), createStaffWithRole(RoleName::InventoryManager)))->toThrow(BusinessRuleException::class);

    expect(GoodsReceipt::withoutBranchScope()->count())->toBe(0);
    expect(StockLevel::withoutBranchScope()->count())->toBe(0);
    expect(StockMovement::withoutBranchScope()->count())->toBe(0);
    expect(SupplierLedgerEntry::query()->count())->toBe(0);
    expect(PurchaseOrder::withoutBranchScope()->findOrFail($order->id)->status)->toBe(PurchaseOrderStatus::Approved);

    // The failed attempt gave its receipt number back.
    app(FiscalCalendarService::class)->reopenPeriod(AccountingPeriod::query()->where('name', '2026-03')->firstOrFail());

    $receipt = app(GoodsReceiptService::class)->receive($order, receiptData([
        ['purchase_order_line_id' => $order->lines[0]->id, 'quantity' => '10'],
    ]), createStaffWithRole(RoleName::InventoryManager));

    expect($receipt->grn_number)->toEndWith('-2026-000001');
});

it('never changes or deletes a receipt', function (): void {
    receiptLedger();
    $world = receiptWorld();
    $order = approvedOrder($world, [['variant_id' => $world['variant']->id, 'quantity' => '10', 'unit_cost' => '5']]);

    $receipt = app(GoodsReceiptService::class)->receive($order, receiptData([
        ['purchase_order_line_id' => $order->lines[0]->id, 'quantity' => '10'],
    ]), createStaffWithRole(RoleName::InventoryManager));

    $line = $receipt->lines()->firstOrFail();
    $ledgerEntry = SupplierLedgerEntry::query()->firstOrFail();

    expect(fn () => $receipt->update(['notes' => 'changed']))->toThrow(LogicException::class);
    expect(fn () => $receipt->update(['total' => '1.00']))->toThrow(LogicException::class);
    expect(fn () => $receipt->delete())->toThrow(LogicException::class);
    expect(fn () => $line->update(['quantity' => '99']))->toThrow(LogicException::class);
    expect(fn () => $line->delete())->toThrow(LogicException::class);
    expect(fn () => $ledgerEntry->update(['credit' => '1.00']))->toThrow(LogicException::class);
    expect(fn () => $ledgerEntry->delete())->toThrow(LogicException::class);
});

it('lets branch-bound staff receive only into their own branch', function (): void {
    receiptLedger();
    $ownBranch = Branch::factory()->create();
    $otherBranch = Branch::factory()->create();
    $ownWorld = ['branch' => $ownBranch, 'warehouse' => Warehouse::factory()->create(['branch_id' => $ownBranch->id]), 'supplier' => Supplier::factory()->create(), 'variant' => Product::factory()->create()->defaultVariant];
    $otherWorld = ['branch' => $otherBranch, 'warehouse' => Warehouse::factory()->create(['branch_id' => $otherBranch->id]), 'supplier' => $ownWorld['supplier'], 'variant' => $ownWorld['variant']];

    $ownOrder = approvedOrder($ownWorld, [['variant_id' => $ownWorld['variant']->id, 'quantity' => '5', 'unit_cost' => '10']]);
    $otherOrder = approvedOrder($otherWorld, [['variant_id' => $ownWorld['variant']->id, 'quantity' => '5', 'unit_cost' => '10']]);
    $service = app(GoodsReceiptService::class);

    $staff = createBranchStaff($ownBranch);
    $this->actingAs($staff);

    $receipt = $service->receive($ownOrder, receiptData([['purchase_order_line_id' => $ownOrder->lines[0]->id, 'quantity' => '5']]), $staff);

    expect($receipt->branch_id)->toEqual($ownBranch->id);
    expect(JournalEntry::withoutBranchScope()->findOrFail($receipt->journal_entry_id)->branch_id)->toEqual($ownBranch->id);

    expect(fn () => $service->receive($otherOrder, receiptData([['purchase_order_line_id' => $otherOrder->lines[0]->id, 'quantity' => '5']], ['supplier_invoice_number' => 'OTHER']), $staff))
        ->toThrow(BranchAccessDeniedException::class);

    // The refused attempt left nothing behind in the other branch.
    expect(StockLevel::withoutBranchScope()->where('warehouse_id', $otherWorld['warehouse']->id)->count())->toBe(0);
    expect(GoodsReceipt::withoutBranchScope()->where('branch_id', $otherBranch->id)->count())->toBe(0);
    expect(PurchaseOrder::withoutBranchScope()->findOrFail($otherOrder->id)->status)->toBe(PurchaseOrderStatus::Approved);
});
