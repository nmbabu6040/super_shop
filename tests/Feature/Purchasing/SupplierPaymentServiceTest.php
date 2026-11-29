<?php

declare(strict_types=1);

use App\Enums\AccountType;
use App\Enums\RoleName;
use App\Exceptions\BranchAccessDeniedException;
use App\Exceptions\BusinessRuleException;
use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\Branch;
use App\Models\GoodsReceipt;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierPayment;
use App\Models\Warehouse;
use App\Services\Accounting\FiscalCalendarService;
use App\Services\Purchasing\GoodsReceiptService;
use App\Services\Purchasing\PurchaseOrderService;
use App\Services\Purchasing\SupplierBalanceService;
use App\Services\Purchasing\SupplierPayableService;
use App\Services\Purchasing\SupplierPaymentService;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    seedRbac();
});

/**
 * The fiscal year 2026 and the accounts purchases and payments post to.
 *
 * @return array{inventory: Account, vat: Account, payable: Account, adjustments: Account, cash: Account, bank: Account, mobile: Account}
 */
function paymentLedger(): array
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
        'cash' => $make('1110', AccountType::Asset, 'cash'),
        'bank' => $make('1120', AccountType::Asset, 'bank'),
        'mobile' => $make('1130', AccountType::Asset, 'mobile_banking'),
    ];
}

/**
 * A supplier with 30 payment days and a received order worth the given amount (no VAT), in the given branch.
 *
 * @return array{supplier: Supplier, branch: ?Branch, receipt: GoodsReceipt}
 */
function receivedReceipt(string $amount, ?Branch $branch = null, ?Supplier $supplier = null, string $receiptDate = '2026-03-15', string $invoice = ''): array
{
    $supplier ??= Supplier::factory()->create(['payment_terms_days' => 30]);
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch?->id]);
    $variant = Product::factory()->create()->defaultVariant;
    $orders = app(PurchaseOrderService::class);

    $order = $orders->create([
        'supplier_id' => $supplier->id,
        'warehouse_id' => $warehouse->id,
        'order_date' => '2026-03-10',
        'lines' => [['variant_id' => $variant->id, 'quantity' => '1', 'unit_cost' => $amount, 'tax_rate' => '0']],
    ], createStaffWithRole(RoleName::InventoryManager));
    $order = $orders->approve($order, createStaffWithRole(RoleName::InventoryManager));

    $receipt = app(GoodsReceiptService::class)->receive($order, [
        'receipt_date' => $receiptDate,
        'supplier_invoice_number' => $invoice !== '' ? $invoice : 'INV-' . fake()->unique()->numerify('#####'),
        'lines' => [['purchase_order_line_id' => $order->lines[0]->id, 'quantity' => '1']],
    ], createStaffWithRole(RoleName::InventoryManager));

    return ['supplier' => $supplier, 'branch' => $branch, 'receipt' => $receipt];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function paymentData(Supplier $supplier, string $amount, array $allocations = [], array $overrides = []): array
{
    return array_merge([
        'supplier_id' => $supplier->id,
        'branch_id' => null,
        'payment_date' => '2026-03-20',
        'method' => 'bank',
        'amount' => $amount,
        'reference' => 'CHQ-1',
        'notes' => 'Part payment',
        'allocations' => $allocations,
    ], $overrides);
}

/**
 * @return array<int, array{debit: string, credit: string}>
 */
function paymentJournalTotals(JournalEntry $entry): array
{
    $totals = [];

    foreach ($entry->lines as $line) {
        $totals[$line->account_id]['debit'] = bcadd($totals[$line->account_id]['debit'] ?? '0', (string) $line->debit, 2);
        $totals[$line->account_id]['credit'] = bcadd($totals[$line->account_id]['credit'] ?? '0', (string) $line->credit, 2);
    }

    return $totals;
}

/**
 * Builds the failing payment of a named scenario: returns the data (datasets hold names, not closures).
 *
 * @return array<string, mixed>
 */
function invalidPaymentData(string $scenario): array
{
    $first = receivedReceipt('1000');
    $supplier = $first['supplier'];
    $receiptId = $first['receipt']->id;
    $other = receivedReceipt('500');
    $branch = Branch::factory()->create();

    return match ($scenario) {
        'an unknown supplier' => paymentData($supplier, '100', [], ['supplier_id' => 999999]),
        'a deleted supplier' => (function () use ($supplier): array {
            $supplier->delete();

            return paymentData($supplier, '100');
        })(),
        'an unknown method' => paymentData($supplier, '100', [], ['method' => 'barter']),
        'zero amount' => paymentData($supplier, '0'),
        'text amount' => paymentData($supplier, 'lots'),
        'three decimals' => paymentData($supplier, '10.555'),
        'a future date' => paymentData($supplier, '100', [], ['payment_date' => CarbonImmutable::today()->addDay()->format('Y-m-d')]),
        'an impossible date' => paymentData($supplier, '100', [], ['payment_date' => '2026-02-31']),
        'an unknown branch' => paymentData($supplier, '100', [], ['branch_id' => 999999]),
        'more allocated than paid' => paymentData($supplier, '100', [$receiptId => '100.01']),
        'more than the receipt is worth' => paymentData($supplier, '5000', [$receiptId => '1000.01']),
        'a receipt of another supplier' => paymentData($supplier, '100', [$other['receipt']->id => '100']),
        'an unknown receipt' => paymentData($supplier, '100', [999999 => '100']),
        'a receipt of another branch' => paymentData($supplier, '100', [$receiptId => '100'], ['branch_id' => $branch->id]),
    };
}

it('pays a receipt in part, posts the entry and lowers the supplier debt', function (): void {
    $accounts = paymentLedger();
    $world = receivedReceipt('1000');
    $payer = createStaffWithRole(RoleName::Accountant);

    $payment = app(SupplierPaymentService::class)->create(
        paymentData($world['supplier'], '400', [$world['receipt']->id => '400']),
        $payer
    );

    expect($payment->payment_number)->toMatch('/^PAY-HO-2026-000001$/');
    expect($payment->created_by)->toEqual($payer->id);
    expect($payment->amount)->toBe('400.00');
    expect($payment->allocated_amount)->toBe('400.00');
    expect($payment->unallocatedAmount())->toBe('0.00');
    expect($payment->allocations)->toHaveCount(1);

    // Accounts: Dr Accounts Payable, Cr Bank.
    $entry = JournalEntry::withoutBranchScope()->with('lines')->findOrFail($payment->journal_entry_id);
    $totals = paymentJournalTotals($entry);

    expect($entry->source_type)->toBe('supplier_payment');
    expect($totals[$accounts['payable']->id])->toBe(['debit' => '400.00', 'credit' => '0.00']);
    expect($totals[$accounts['bank']->id])->toBe(['debit' => '0.00', 'credit' => '400.00']);

    // The receipt and the supplier ledger.
    $payables = app(SupplierPayableService::class);

    expect($payables->paidAmount($world['receipt']->id))->toBe('400.00');
    expect($payables->outstandingReceipts($world['supplier']->id, null)->pluck('outstanding')->all())->toBe(['600.00']);
    expect(SupplierLedgerEntry::query()->where('entry_type', 'payment')->firstOrFail()->debit)->toBe('400.00');
    expect(app(SupplierBalanceService::class)->balance($world['supplier']->id))->toBe('600.00');
});

it('uses the account of the chosen payment method', function (string $method, string $accountKey): void {
    $accounts = paymentLedger();
    $world = receivedReceipt('100');

    $payment = app(SupplierPaymentService::class)->create(
        paymentData($world['supplier'], '100', [$world['receipt']->id => '100'], ['method' => $method]),
        createStaffWithRole(RoleName::Accountant)
    );

    $totals = paymentJournalTotals(JournalEntry::withoutBranchScope()->with('lines')->findOrFail($payment->journal_entry_id));

    expect($totals[$accounts[$accountKey]->id]['credit'])->toBe('100.00');
})->with([
    ['cash', 'cash'],
    ['bank', 'bank'],
    ['mobile_banking', 'mobile'],
]);

it('keeps what is not assigned as an advance and assigns it later', function (): void {
    paymentLedger();
    $world = receivedReceipt('1000');
    $service = app(SupplierPaymentService::class);
    $payables = app(SupplierPayableService::class);
    $actor = createStaffWithRole(RoleName::Accountant);

    // 1500 paid, 1000 assigned: 500 stays an advance.
    $payment = $service->create(paymentData($world['supplier'], '1500', [$world['receipt']->id => '1000']), $actor);

    expect($payment->unallocatedAmount())->toBe('500.00');
    expect($payables->unallocatedAdvance($world['supplier']->id))->toBe('500.00');
    expect($payables->outstandingReceipts($world['supplier']->id, null))->toHaveCount(0);

    // A new receipt arrives; the advance settles part of it.
    $second = receivedReceipt('800', null, $world['supplier']);
    $updated = $service->allocateAdvance($payment, [$second['receipt']->id => '300'], $actor);

    expect($updated->allocated_amount)->toBe('1300.00');
    expect($updated->unallocatedAmount())->toBe('200.00');
    expect($payables->unallocatedAdvance($world['supplier']->id))->toBe('200.00');
    expect($payables->paidAmount($second['receipt']->id))->toBe('300.00');

    // More than the advance, or more than the receipt still needs, is refused.
    expect(fn () => $service->allocateAdvance($payment, [$second['receipt']->id => '200.01'], $actor))->toThrow(BusinessRuleException::class);
    expect(fn () => $service->allocateAdvance($payment, [$second['receipt']->id => '0'], $actor))->toThrow(BusinessRuleException::class);
    expect(fn () => $service->allocateAdvance($payment, [], $actor))->toThrow(BusinessRuleException::class);

    // Debt: 1000 + 800 owed, 1500 paid = 300.
    expect(app(SupplierBalanceService::class)->balance($world['supplier']->id))->toBe('300.00');
});

it('refuses to pay a receipt twice over', function (): void {
    paymentLedger();
    $world = receivedReceipt('1000');
    $service = app(SupplierPaymentService::class);
    $actor = createStaffWithRole(RoleName::Accountant);

    $service->create(paymentData($world['supplier'], '700', [$world['receipt']->id => '700']), $actor);

    expect(fn () => $service->create(paymentData($world['supplier'], '400', [$world['receipt']->id => '400']), $actor))
        ->toThrow(BusinessRuleException::class);

    // The remaining 300 can still be paid.
    $service->create(paymentData($world['supplier'], '300', [$world['receipt']->id => '300']), $actor);

    expect(app(SupplierPayableService::class)->outstandingReceipts($world['supplier']->id, null))->toHaveCount(0);
});

it('rejects invalid payments and changes nothing', function (string $scenario): void {
    paymentLedger();
    $data = invalidPaymentData($scenario);

    expect(fn () => app(SupplierPaymentService::class)->create($data, createStaffWithRole(RoleName::Accountant)))
        ->toThrow(BusinessRuleException::class);

    expect(SupplierPayment::withoutBranchScope()->count())->toBe(0);
    expect(SupplierLedgerEntry::query()->where('entry_type', 'payment')->count())->toBe(0);
    expect(JournalEntry::withoutBranchScope()->where('source_type', 'supplier_payment')->count())->toBe(0);
})->with([
    'an unknown supplier',
    'a deleted supplier',
    'an unknown method',
    'zero amount',
    'text amount',
    'three decimals',
    'a future date',
    'an impossible date',
    'an unknown branch',
    'more allocated than paid',
    'more than the receipt is worth',
    'a receipt of another supplier',
    'an unknown receipt',
    'a receipt of another branch',
]);

it('saves nothing when the accounting period is closed', function (): void {
    paymentLedger();
    $world = receivedReceipt('1000');

    app(FiscalCalendarService::class)->closePeriod(
        AccountingPeriod::query()->where('name', '2026-03')->firstOrFail(),
        createHeadOfficeAdmin()
    );

    expect(fn () => app(SupplierPaymentService::class)->create(
        paymentData($world['supplier'], '400', [$world['receipt']->id => '400']),
        createStaffWithRole(RoleName::Accountant)
    ))->toThrow(BusinessRuleException::class);

    expect(SupplierPayment::withoutBranchScope()->count())->toBe(0);
    expect(app(SupplierPayableService::class)->paidAmount($world['receipt']->id))->toBe('0.00');

    // The failed attempt gave its number back.
    app(FiscalCalendarService::class)->reopenPeriod(AccountingPeriod::query()->where('name', '2026-03')->firstOrFail());

    $payment = app(SupplierPaymentService::class)->create(
        paymentData($world['supplier'], '400', [$world['receipt']->id => '400']),
        createStaffWithRole(RoleName::Accountant)
    );

    expect($payment->payment_number)->toEndWith('-2026-000001');
});

it('voids a payment: entry reversed, debt restored, receipt unpaid again', function (): void {
    $accounts = paymentLedger();
    $world = receivedReceipt('1000');
    $service = app(SupplierPaymentService::class);
    $actor = createStaffWithRole(RoleName::Accountant);

    $payment = $service->create(paymentData($world['supplier'], '400', [$world['receipt']->id => '400']), $actor);

    $this->travelTo(CarbonImmutable::parse('2026-03-25 10:00:00'));

    $voided = $service->void($payment, $actor, 'Wrong supplier');

    expect($voided->isVoided())->toBeTrue();
    expect($voided->void_reason)->toBe('Wrong supplier');
    expect($voided->voided_by)->toEqual($actor->id);

    // The accounting entry is reversed: the payable and the bank are back where they were.
    $original = JournalEntry::withoutBranchScope()->findOrFail($payment->journal_entry_id);
    $reversal = JournalEntry::withoutBranchScope()->with('lines')->where('reverses_entry_id', $original->id)->firstOrFail();
    $totals = paymentJournalTotals($reversal);

    expect($original->isReversed())->toBeTrue();
    expect($totals[$accounts['payable']->id])->toBe(['debit' => '0.00', 'credit' => '400.00']);
    expect($totals[$accounts['bank']->id])->toBe(['debit' => '400.00', 'credit' => '0.00']);

    // The supplier ledger and the receipt.
    expect(app(SupplierBalanceService::class)->balance($world['supplier']->id))->toBe('1000.00');
    expect(app(SupplierPayableService::class)->paidAmount($world['receipt']->id))->toBe('0.00');
    expect(app(SupplierPayableService::class)->outstandingReceipts($world['supplier']->id, null)->pluck('outstanding')->all())->toBe(['1000.00']);
    expect(app(SupplierPayableService::class)->unallocatedAdvance($world['supplier']->id))->toBe('0.00');

    // A voided payment cannot be voided or used again.
    expect(fn () => $service->void($payment, $actor, 'Again'))->toThrow(BusinessRuleException::class);
    expect(fn () => $service->allocateAdvance($payment, [$world['receipt']->id => '1'], $actor))->toThrow(BusinessRuleException::class);

    // The freed receipt can be paid again.
    $service->create(paymentData($world['supplier'], '1000', [$world['receipt']->id => '1000'], ['payment_date' => '2026-03-25']), $actor);

    expect(app(SupplierPayableService::class)->outstandingReceipts($world['supplier']->id, null))->toHaveCount(0);
});

it('never changes or deletes a payment, its allocations or its ledger lines', function (): void {
    paymentLedger();
    $world = receivedReceipt('1000');

    $payment = app(SupplierPaymentService::class)->create(
        paymentData($world['supplier'], '400', [$world['receipt']->id => '400']),
        createStaffWithRole(RoleName::Accountant)
    );

    $allocation = $payment->allocations()->firstOrFail();

    expect(fn () => $payment->update(['amount' => '1.00']))->toThrow(LogicException::class);
    expect(fn () => $payment->update(['notes' => 'changed']))->toThrow(LogicException::class);
    expect(fn () => $payment->delete())->toThrow(LogicException::class);
    expect(fn () => $allocation->update(['amount' => '1.00']))->toThrow(LogicException::class);
    expect(fn () => $allocation->delete())->toThrow(LogicException::class);
});

it('pays receipts of a branch only from that branch, and keeps other branches out of reach', function (): void {
    paymentLedger();
    $ownBranch = Branch::factory()->create();
    $otherBranch = Branch::factory()->create();
    $supplier = Supplier::factory()->create(['payment_terms_days' => 30]);

    $own = receivedReceipt('500', $ownBranch, $supplier);
    $other = receivedReceipt('500', $otherBranch, $supplier);
    $service = app(SupplierPaymentService::class);

    $staff = createBranchStaff($ownBranch);
    $this->actingAs($staff);

    $payment = $service->create(paymentData($supplier, '500', [$own['receipt']->id => '500'], ['branch_id' => $ownBranch->id]), $staff);

    expect($payment->branch_id)->toEqual($ownBranch->id);
    expect(JournalEntry::withoutBranchScope()->findOrFail($payment->journal_entry_id)->branch_id)->toEqual($ownBranch->id);
    expect($payment->payment_number)->toContain($ownBranch->code);

    // A receipt of another branch cannot even be seen, so it cannot be paid.
    expect(fn () => $service->create(paymentData($supplier, '500', [$other['receipt']->id => '500'], ['branch_id' => $ownBranch->id]), $staff))
        ->toThrow(BusinessRuleException::class);

    // Paying from the other branch, or from head office, is refused outright.
    expect(fn () => $service->create(paymentData($supplier, '100', [], ['branch_id' => $otherBranch->id]), $staff))
        ->toThrow(BranchAccessDeniedException::class);
    expect(fn () => $service->create(paymentData($supplier, '100', [], ['branch_id' => null]), $staff))
        ->toThrow(BranchAccessDeniedException::class);

    // Head office can pay the other branch's receipt, naming that branch.
    $this->actingAs(createHeadOfficeAdmin());

    $headOfficePayment = $service->create(
        paymentData($supplier, '500', [$other['receipt']->id => '500'], ['branch_id' => $otherBranch->id]),
        createHeadOfficeAdmin()
    );

    expect($headOfficePayment->branch_id)->toEqual($otherBranch->id);
});

it('builds a supplier statement with opening balance and running balance', function (): void {
    paymentLedger();
    $supplier = Supplier::factory()->create(['payment_terms_days' => 30]);
    $first = receivedReceipt('1000', null, $supplier, '2026-02-10');
    $second = receivedReceipt('600', null, $supplier, '2026-03-12');
    $service = app(SupplierPaymentService::class);
    $actor = createStaffWithRole(RoleName::Accountant);

    $service->create(paymentData($supplier, '300', [$first['receipt']->id => '300'], ['payment_date' => '2026-03-20']), $actor);

    $statement = app(App\Services\Purchasing\SupplierLedgerService::class)
        ->statement($supplier, CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-03-31'));

    expect($statement['opening'])->toBe('1000.00');
    expect(array_column($statement['rows'], 'type'))->toBe(['receipt', 'payment']);
    expect(array_column($statement['rows'], 'balance'))->toBe(['1600.00', '1300.00']);
    expect($statement['total_credit'])->toBe('600.00');
    expect($statement['total_debit'])->toBe('300.00');
    expect($statement['closing'])->toBe('1300.00');
});

it('groups unpaid receipts by how long they are overdue', function (): void {
    paymentLedger();
    $supplier = Supplier::factory()->create(['payment_terms_days' => 30]);

    // Due dates: receipt date + 30 days.
    receivedReceipt('100', null, $supplier, '2026-03-01');   // due 2026-03-31
    receivedReceipt('200', null, $supplier, '2026-01-20');   // due 2026-02-19
    receivedReceipt('300', null, $supplier, '2026-03-25');   // due 2026-04-24
    $partlyPaid = receivedReceipt('400', null, $supplier, '2026-03-02'); // due 2026-04-01

    app(SupplierPaymentService::class)->create(
        paymentData($supplier, '150', [$partlyPaid['receipt']->id => '150'], ['payment_date' => '2026-03-26']),
        createStaffWithRole(RoleName::Accountant)
    );

    $report = app(App\Services\Purchasing\PayablesAgingService::class)->report(CarbonImmutable::parse('2026-04-10'));

    expect($report['rows'])->toHaveCount(1);
    expect($report['rows'][0]['supplier']->id)->toEqual($supplier->id);
    // 2026-03-31 is 10 days overdue; 2026-04-01 is 9 days overdue (250 left); 2026-02-19 is 50 days overdue; 2026-04-24 is not due.
    expect($report['rows'][0]['d1_30'])->toBe('350.00');
    expect($report['rows'][0]['d31_60'])->toBe('200.00');
    expect($report['rows'][0]['not_due'])->toBe('300.00');
    expect($report['rows'][0]['total'])->toBe('850.00');
    expect($report['totals']['total'])->toBe('850.00');
});
