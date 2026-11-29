<?php

declare(strict_types=1);

use App\Enums\AccountType;
use App\Enums\JournalEntryStatus;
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
use App\Models\PurchaseReturn;
use App\Models\StockBatch;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\Warehouse;
use App\Services\Accounting\FiscalCalendarService;
use App\Services\Inventory\StockService;
use App\Services\Purchasing\GoodsReceiptService;
use App\Services\Purchasing\PurchaseOrderService;
use App\Services\Purchasing\PurchaseReturnService;
use App\Services\Purchasing\SupplierBalanceService;
use App\Services\Purchasing\SupplierPayableService;
use App\Services\Purchasing\SupplierPaymentService;
use App\Support\Inventory\StockChange;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    seedRbac();
});

/**
 * The fiscal year 2026 and the accounts purchases, payments and returns post to.
 *
 * @return array{inventory: Account, vat: Account, payable: Account, adjustments: Account}
 */
function returnLedger(): array
{
    app(FiscalCalendarService::class)->createFiscalYear('FY 2026', CarbonImmutable::parse('2026-01-01'));

    $make = static function (string $code, AccountType $type, string $systemKey): Account {
        $account = Account::factory()->create(['code' => $code, 'type' => $type]);
        $account->forceFill(['system_key' => $systemKey])->save();

        return $account;
    };

    $accounts = [
        'inventory' => $make('1150', AccountType::Asset, 'inventory'),
        'vat' => $make('1160', AccountType::Asset, 'input_vat'),
        'payable' => $make('2110', AccountType::Liability, 'accounts_payable'),
        'adjustments' => $make('5200', AccountType::Expense, 'inventory_adjustments'),
    ];

    $make('1110', AccountType::Asset, 'cash');
    $make('1120', AccountType::Asset, 'bank');
    $make('1130', AccountType::Asset, 'mobile_banking');

    return $accounts;
}

/**
 * A goods receipt for 10 units (default: 100.00 each, 50.00 discount, 15% VAT -> credit base 950.00, VAT 142.50).
 *
 * @param  array<string, mixed>  $productAttributes
 * @param  array<string, mixed>  $lineOverrides
 * @return array{receipt: GoodsReceipt, supplier: Supplier, warehouse: Warehouse, variant: App\Models\ProductVariant, branch: ?Branch}
 */
function returnableReceipt(array $productAttributes = [], array $lineOverrides = [], ?Branch $branch = null, ?App\Models\ProductVariant $variant = null, ?Warehouse $warehouse = null, ?Supplier $supplier = null, array $batch = []): array
{
    $supplier ??= Supplier::factory()->create(['payment_terms_days' => 30]);
    $warehouse ??= Warehouse::factory()->create(['branch_id' => $branch?->id]);
    $variant ??= Product::factory()->create($productAttributes)->defaultVariant;
    $orders = app(PurchaseOrderService::class);

    $order = $orders->create([
        'supplier_id' => $supplier->id,
        'warehouse_id' => $warehouse->id,
        'order_date' => '2026-03-10',
        'lines' => [array_merge(['variant_id' => $variant->id, 'quantity' => '10', 'unit_cost' => '100', 'discount_amount' => '50', 'tax_rate' => '15'], $lineOverrides)],
    ], createStaffWithRole(RoleName::InventoryManager));
    $order = $orders->approve($order, createStaffWithRole(RoleName::InventoryManager));

    $receipt = app(GoodsReceiptService::class)->receive($order, [
        'receipt_date' => '2026-03-15',
        'supplier_invoice_number' => 'INV-' . fake()->unique()->numerify('#####'),
        'lines' => [array_merge(['purchase_order_line_id' => $order->lines[0]->id, 'quantity' => $lineOverrides['quantity'] ?? '10'], $batch)],
    ], createStaffWithRole(RoleName::InventoryManager));

    return ['receipt' => $receipt, 'supplier' => $supplier, 'warehouse' => $warehouse, 'variant' => $variant, 'branch' => $branch];
}

/**
 * @param  array<int, array<string, mixed>>  $rows
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function returnData(array $rows, array $overrides = []): array
{
    return array_merge([
        'return_date' => '2026-03-20',
        'reason' => 'Damaged on arrival',
        'notes' => 'Photos sent',
        'lines' => $rows,
    ], $overrides);
}

/**
 * @return array<int, array{debit: string, credit: string}>
 */
function returnJournalTotals(JournalEntry $entry): array
{
    $totals = [];

    foreach ($entry->lines as $line) {
        $totals[$line->account_id]['debit'] = bcadd($totals[$line->account_id]['debit'] ?? '0', (string) $line->debit, 2);
        $totals[$line->account_id]['credit'] = bcadd($totals[$line->account_id]['credit'] ?? '0', (string) $line->credit, 2);
    }

    return $totals;
}

/**
 * Builds the failing return of a named scenario: returns [receipt, data] (datasets hold names, not closures).
 *
 * @return array{0: GoodsReceipt, 1: array<string, mixed>}
 */
function invalidReturn(string $scenario): array
{
    $world = returnableReceipt();
    $receipt = $world['receipt'];
    $lineId = $receipt->lines[0]->id;
    $row = ['goods_receipt_line_id' => $lineId, 'quantity' => '4'];
    $other = returnableReceipt();

    return match ($scenario) {
        'no rows' => [$receipt, returnData([])],
        'only empty quantities' => [$receipt, returnData([['goods_receipt_line_id' => $lineId, 'quantity' => '']])],
        'zero quantity' => [$receipt, returnData([[...$row, 'quantity' => '0']])],
        'text quantity' => [$receipt, returnData([[...$row, 'quantity' => 'four']])],
        'more than received' => [$receipt, returnData([[...$row, 'quantity' => '10.0001']])],
        'the same line twice over the limit' => [$receipt, returnData([[...$row, 'quantity' => '6'], [...$row, 'quantity' => '5']])],
        'a line of another receipt' => [$receipt, returnData([['goods_receipt_line_id' => $other['receipt']->lines[0]->id, 'quantity' => '1']])],
        'an unknown line' => [$receipt, returnData([['goods_receipt_line_id' => 999999, 'quantity' => '1']])],
        'no reason' => [$receipt, returnData([$row], ['reason' => '  '])],
        'a future date' => [$receipt, returnData([$row], ['return_date' => CarbonImmutable::today()->addDay()->format('Y-m-d')])],
        'a date before the receipt' => [$receipt, returnData([$row], ['return_date' => '2026-03-01'])],
        'an impossible date' => [$receipt, returnData([$row], ['return_date' => '2026-02-31'])],
        'goods already returned in a pending return' => (function () use ($receipt, $row): array {
            app(PurchaseReturnService::class)->create($receipt, returnData([[...$row, 'quantity' => '8']]), createStaffWithRole(RoleName::InventoryManager));

            return [$receipt, returnData([[...$row, 'quantity' => '3']])];
        })(),
    };
}

it('records a pending return and works out the credit itself', function (): void {
    returnLedger();
    $world = returnableReceipt();
    $maker = createStaffWithRole(RoleName::InventoryManager);

    $return = app(PurchaseReturnService::class)->create($world['receipt'], returnData([
        ['goods_receipt_line_id' => $world['receipt']->lines[0]->id, 'quantity' => '4'],
    ]), $maker);

    // 4 of 10: 950.00 x 4/10 = 380.00 credit base, 15% VAT = 57.00.
    expect($return->status)->toBe(JournalEntryStatus::Pending);
    expect($return->return_number)->toMatch('/^PRN-.+-2026-000001$/');
    expect($return->created_by)->toEqual($maker->id);
    expect($return->supplier_id)->toEqual($world['supplier']->id);
    expect($return->subtotal)->toBe('380.00');
    expect($return->tax_total)->toBe('57.00');
    expect($return->total)->toBe('437.00');
    expect($return->lines[0]->quantity)->toBe('4.0000');
    expect($return->lines[0]->line_total)->toBe('437.00');

    // Nothing happens to stock, accounts or the supplier's debt until it is approved.
    expect(StockMovement::withoutBranchScope()->where('movement_type', 'purchase_return')->count())->toBe(0);
    expect(SupplierLedgerEntry::query()->where('entry_type', 'return')->count())->toBe(0);
    expect(app(SupplierBalanceService::class)->balance($world['supplier']->id))->toBe('1092.50');
});

it('gives the exact remainder when everything that is left is returned', function (): void {
    returnLedger();
    $world = returnableReceipt();
    $service = app(PurchaseReturnService::class);
    $maker = createStaffWithRole(RoleName::InventoryManager);
    $lineId = $world['receipt']->lines[0]->id;

    $first = $service->create($world['receipt'], returnData([['goods_receipt_line_id' => $lineId, 'quantity' => '3.3333']]), $maker);
    $second = $service->create($world['receipt'], returnData([['goods_receipt_line_id' => $lineId, 'quantity' => '6.6667']]), $maker);

    // The two credits add up to the whole receipt, to the cent.
    expect(bcadd($first->subtotal, $second->subtotal, 2))->toBe('950.00');
    expect(bcadd($first->tax_total, $second->tax_total, 2))->toBe('142.50');
    expect(bcadd($first->total, $second->total, 2))->toBe('1092.50');

    // Nothing is left to return.
    $returnable = $service->returnableLines($world['receipt']);

    expect($returnable[0]['remaining'])->toBe('0.0000');
    expect($returnable[0]['returned'])->toBe('10.0000');
});

it('approves: stock goes out of the same batch, accounts are posted, the debt falls', function (): void {
    $accounts = returnLedger();
    $expiry = CarbonImmutable::today()->addDays(200)->format('Y-m-d');
    $world = returnableReceipt(['track_batches' => true, 'track_expiry' => true], [], null, null, null, null, ['batch_number' => 'lot-1', 'expiry_date' => $expiry]);
    $service = app(PurchaseReturnService::class);

    $return = $service->create($world['receipt'], returnData([
        ['goods_receipt_line_id' => $world['receipt']->lines[0]->id, 'quantity' => '4'],
    ]), createStaffWithRole(RoleName::InventoryManager));

    $approved = $service->approve($return, createStaffWithRole(RoleName::InventoryManager));

    expect($approved->status)->toBe(JournalEntryStatus::Posted);
    expect($approved->reviewed_at)->not->toBeNull();

    // Stock: 10 received, 4 sent back from batch LOT-1.
    $batch = StockBatch::query()->where('batch_number', 'LOT-1')->firstOrFail();

    expect(StockLevel::withoutBranchScope()->where('batch_id', $batch->id)->firstOrFail()->quantity)->toBe('6.0000');

    $movement = StockMovement::withoutBranchScope()->where('movement_type', 'purchase_return')->firstOrFail();

    expect($movement->quantity)->toBe('-4.0000');
    expect($movement->batch_id)->toEqual($batch->id);
    expect($movement->source_type)->toBe('purchase_return');
    expect($movement->source_id)->toEqual($return->id);
    // The receipt valued the stock at 95.00 a unit (950.00 / 10), so 4 units leave at 380.00.
    expect($movement->total_cost)->toBe('-380.00');

    $line = $approved->lines()->firstOrFail();

    expect($line->stock_movement_id)->toEqual($movement->id);
    expect($line->stock_value)->toBe('380.00');

    // Accounts: Dr Accounts Payable 437.00; Cr Inventory 380.00 and Input VAT 57.00.
    $entry = JournalEntry::withoutBranchScope()->with('lines')->findOrFail($approved->journal_entry_id);
    $totals = returnJournalTotals($entry);

    expect($entry->source_type)->toBe('purchase_return');
    expect($totals[$accounts['payable']->id])->toBe(['debit' => '437.00', 'credit' => '0.00']);
    expect($totals[$accounts['inventory']->id])->toBe(['debit' => '0.00', 'credit' => '380.00']);
    expect($totals[$accounts['vat']->id])->toBe(['debit' => '0.00', 'credit' => '57.00']);
    expect($totals)->toHaveCount(3);

    // The supplier's debt and the receipt's unpaid amount fall by the credit note.
    expect(SupplierLedgerEntry::query()->where('entry_type', 'return')->firstOrFail()->debit)->toBe('437.00');
    expect(app(SupplierBalanceService::class)->balance($world['supplier']->id))->toBe('655.50');
    expect(app(SupplierPayableService::class)->outstandingReceipts($world['supplier']->id, null)->pluck('outstanding')->all())->toBe(['655.50']);
});

it('books the difference to inventory adjustments when the average cost is not the receipt cost', function (): void {
    $accounts = returnLedger();
    $supplier = Supplier::factory()->create(['payment_terms_days' => 30]);
    $warehouse = Warehouse::factory()->create();
    $variant = Product::factory()->create()->defaultVariant;
    $lineOverrides = ['discount_amount' => '0', 'tax_rate' => '0'];

    // 10 at 100.00, then 10 at 200.00: the average cost is 150.00.
    $first = returnableReceipt([], $lineOverrides, null, $variant, $warehouse, $supplier);
    returnableReceipt([], [...$lineOverrides, 'unit_cost' => '200'], null, $variant, $warehouse, $supplier);

    $service = app(PurchaseReturnService::class);
    $return = $service->create($first['receipt'], returnData([['goods_receipt_line_id' => $first['receipt']->lines[0]->id, 'quantity' => '4']]), createStaffWithRole(RoleName::InventoryManager));
    $approved = $service->approve($return, createStaffWithRole(RoleName::InventoryManager));

    // The supplier credits 4 x 100.00 = 400.00, but the stock leaves at 4 x 150.00 = 600.00.
    $totals = returnJournalTotals(JournalEntry::withoutBranchScope()->with('lines')->findOrFail($approved->journal_entry_id));

    expect($totals[$accounts['payable']->id])->toBe(['debit' => '400.00', 'credit' => '0.00']);
    expect($totals[$accounts['inventory']->id])->toBe(['debit' => '0.00', 'credit' => '600.00']);
    expect($totals[$accounts['adjustments']->id])->toBe(['debit' => '200.00', 'credit' => '0.00']);
});

it('rejects invalid returns and stores nothing new', function (string $scenario): void {
    returnLedger();
    [$receipt, $data] = invalidReturn($scenario);
    $existing = PurchaseReturn::withoutBranchScope()->count();

    expect(fn () => app(PurchaseReturnService::class)->create($receipt, $data, createStaffWithRole(RoleName::InventoryManager)))
        ->toThrow(BusinessRuleException::class);

    expect(PurchaseReturn::withoutBranchScope()->count())->toBe($existing);
})->with([
    'no rows',
    'only empty quantities',
    'zero quantity',
    'text quantity',
    'more than received',
    'the same line twice over the limit',
    'a line of another receipt',
    'an unknown line',
    'no reason',
    'a future date',
    'a date before the receipt',
    'an impossible date',
    'goods already returned in a pending return',
]);

it('frees the quantity of a rejected return, and counts the quantity of a pending one', function (): void {
    returnLedger();
    $world = returnableReceipt();
    $service = app(PurchaseReturnService::class);
    $maker = createStaffWithRole(RoleName::InventoryManager);
    $checker = createStaffWithRole(RoleName::InventoryManager);
    $lineId = $world['receipt']->lines[0]->id;

    $pending = $service->create($world['receipt'], returnData([['goods_receipt_line_id' => $lineId, 'quantity' => '7']]), $maker);

    expect($service->returnableLines($world['receipt'])[0]['remaining'])->toBe('3.0000');
    expect(fn () => $service->create($world['receipt'], returnData([['goods_receipt_line_id' => $lineId, 'quantity' => '4']]), $maker))->toThrow(BusinessRuleException::class);

    $rejected = $service->reject($pending, $checker, 'Not agreed with the supplier');

    expect($rejected->status)->toBe(JournalEntryStatus::Rejected);
    expect($rejected->rejection_reason)->toBe('Not agreed with the supplier');
    expect($service->returnableLines($world['receipt'])[0]['remaining'])->toBe('10.0000');
    expect(fn () => $service->approve($pending, $checker))->toThrow(BusinessRuleException::class);

    $service->create($world['receipt'], returnData([['goods_receipt_line_id' => $lineId, 'quantity' => '10']]), $maker);

    expect($service->returnableLines($world['receipt'])[0]['remaining'])->toBe('0.0000');
});

it('needs another person to approve, except for a super administrator', function (): void {
    returnLedger();
    $world = returnableReceipt();
    $service = app(PurchaseReturnService::class);
    $maker = createStaffWithRole(RoleName::InventoryManager);
    $lineId = $world['receipt']->lines[0]->id;

    $return = $service->create($world['receipt'], returnData([['goods_receipt_line_id' => $lineId, 'quantity' => '2']]), $maker);

    expect(fn () => $service->approve($return, $maker))->toThrow(BusinessRuleException::class);
    expect(PurchaseReturn::withoutBranchScope()->findOrFail($return->id)->status)->toBe(JournalEntryStatus::Pending);

    $owner = createStaffWithRole(RoleName::SuperAdmin);
    $ownReturn = $service->create($world['receipt'], returnData([['goods_receipt_line_id' => $lineId, 'quantity' => '2']]), $owner);

    expect($service->approve($ownReturn, $owner)->status)->toBe(JournalEntryStatus::Posted);

    // Approving twice is refused.
    expect(fn () => $service->approve($ownReturn, $owner))->toThrow(BusinessRuleException::class);
});

it('cannot take back goods that were already sold, and changes nothing', function (): void {
    returnLedger();
    $world = returnableReceipt();
    $service = app(PurchaseReturnService::class);

    // 8 of the 10 units are sold.
    app(StockService::class)->apply(new StockChange($world['warehouse']->id, $world['variant']->id, StockMovementType::Sale, '-8'));

    $return = $service->create($world['receipt'], returnData([['goods_receipt_line_id' => $world['receipt']->lines[0]->id, 'quantity' => '5']]), createStaffWithRole(RoleName::InventoryManager));

    expect(fn () => $service->approve($return, createStaffWithRole(RoleName::InventoryManager)))->toThrow(BusinessRuleException::class);

    expect(StockLevel::withoutBranchScope()->firstOrFail()->quantity)->toBe('2.0000');
    expect(JournalEntry::withoutBranchScope()->where('source_type', 'purchase_return')->count())->toBe(0);
    expect(SupplierLedgerEntry::query()->where('entry_type', 'return')->count())->toBe(0);
    expect(PurchaseReturn::withoutBranchScope()->findOrFail($return->id)->status)->toBe(JournalEntryStatus::Pending);
});

it('can send back expired goods', function (): void {
    returnLedger();
    $expiry = CarbonImmutable::today()->addDays(5)->format('Y-m-d');
    $world = returnableReceipt(['track_batches' => true, 'track_expiry' => true], [], null, null, null, null, ['batch_number' => 'SHORT', 'expiry_date' => $expiry]);
    $service = app(PurchaseReturnService::class);

    $return = $service->create($world['receipt'], returnData([['goods_receipt_line_id' => $world['receipt']->lines[0]->id, 'quantity' => '10']]), createStaffWithRole(RoleName::InventoryManager));

    // The batch has expired by the time the return is approved: returning it is still allowed.
    $this->travelTo(CarbonImmutable::now()->addDays(10));

    $service->approve($return, createStaffWithRole(RoleName::InventoryManager));

    expect(StockLevel::withoutBranchScope()->firstOrFail()->quantity)->toBe('0.0000');
});

it('saves nothing when the accounting period is closed', function (): void {
    returnLedger();
    $world = returnableReceipt();
    $service = app(PurchaseReturnService::class);

    $return = $service->create($world['receipt'], returnData([['goods_receipt_line_id' => $world['receipt']->lines[0]->id, 'quantity' => '4']]), createStaffWithRole(RoleName::InventoryManager));

    app(FiscalCalendarService::class)->closePeriod(AccountingPeriod::query()->where('name', '2026-03')->firstOrFail(), createHeadOfficeAdmin());

    expect(fn () => $service->approve($return, createStaffWithRole(RoleName::InventoryManager)))->toThrow(BusinessRuleException::class);

    // The stock movement was rolled back together with the failed posting.
    expect(StockLevel::withoutBranchScope()->firstOrFail()->quantity)->toBe('10.0000');
    expect(StockMovement::withoutBranchScope()->where('movement_type', 'purchase_return')->count())->toBe(0);
    expect(PurchaseReturn::withoutBranchScope()->findOrFail($return->id)->status)->toBe(JournalEntryStatus::Pending);
});

it('lowers what can still be paid on the receipt', function (): void {
    returnLedger();
    $world = returnableReceipt();
    $service = app(PurchaseReturnService::class);
    $payments = app(SupplierPaymentService::class);
    $actor = createStaffWithRole(RoleName::Accountant);
    $receipt = $world['receipt'];

    $service->approve(
        $service->create($receipt, returnData([['goods_receipt_line_id' => $receipt->lines[0]->id, 'quantity' => '4']]), createStaffWithRole(RoleName::InventoryManager)),
        createStaffWithRole(RoleName::InventoryManager)
    );

    // 1092.50 - 437.00 = 655.50 is left, so paying the old full total is refused.
    $paymentData = ['supplier_id' => $world['supplier']->id, 'branch_id' => null, 'payment_date' => '2026-03-25', 'method' => 'cash'];

    expect(fn () => $payments->create([...$paymentData, 'amount' => '1092.50', 'allocations' => [$receipt->id => '1092.50']], $actor))
        ->toThrow(BusinessRuleException::class);

    $payments->create([...$paymentData, 'amount' => '655.50', 'allocations' => [$receipt->id => '655.50']], $actor);

    expect(app(SupplierPayableService::class)->outstandingReceipts($world['supplier']->id, null))->toHaveCount(0);
    expect(app(SupplierBalanceService::class)->balance($world['supplier']->id))->toBe('0.00');
});

it('never changes or deletes a return', function (): void {
    returnLedger();
    $world = returnableReceipt();
    $service = app(PurchaseReturnService::class);

    $approved = $service->approve(
        $service->create($world['receipt'], returnData([['goods_receipt_line_id' => $world['receipt']->lines[0]->id, 'quantity' => '4']]), createStaffWithRole(RoleName::InventoryManager)),
        createStaffWithRole(RoleName::InventoryManager)
    );

    $line = $approved->lines()->firstOrFail();

    expect(fn () => $approved->update(['reason' => 'changed']))->toThrow(LogicException::class);
    expect(fn () => $approved->delete())->toThrow(LogicException::class);
    expect(fn () => $line->update(['quantity' => '1']))->toThrow(LogicException::class);
    expect(fn () => $line->delete())->toThrow(LogicException::class);
});

it('lets branch-bound staff return only goods of their own branch', function (): void {
    returnLedger();
    $ownBranch = Branch::factory()->create();
    $otherBranch = Branch::factory()->create();
    $own = returnableReceipt([], [], $ownBranch);
    $other = returnableReceipt([], [], $otherBranch);
    $service = app(PurchaseReturnService::class);

    $staff = createBranchStaff($ownBranch);
    $this->actingAs($staff);

    $return = $service->create($own['receipt'], returnData([['goods_receipt_line_id' => $own['receipt']->lines[0]->id, 'quantity' => '2']]), $staff);

    expect($return->branch_id)->toEqual($ownBranch->id);
    expect($return->return_number)->toContain($ownBranch->code);

    expect(fn () => $service->create($other['receipt'], returnData([['goods_receipt_line_id' => $other['receipt']->lines[0]->id, 'quantity' => '2']]), $staff))
        ->toThrow(BranchAccessDeniedException::class);

    // The refused attempt left nothing behind and gave its number back.
    expect(PurchaseReturn::withoutBranchScope()->where('branch_id', $otherBranch->id)->count())->toBe(0);

    $this->actingAs(createHeadOfficeAdmin());

    expect($service->create($other['receipt'], returnData([['goods_receipt_line_id' => $other['receipt']->lines[0]->id, 'quantity' => '2']]), createHeadOfficeAdmin())->return_number)
        ->toEndWith('-2026-000001');
});
