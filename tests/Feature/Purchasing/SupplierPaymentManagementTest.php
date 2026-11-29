<?php

declare(strict_types=1);

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\Branch;
use App\Models\GoodsReceipt;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\FiscalCalendarService;
use App\Services\Purchasing\GoodsReceiptService;
use App\Services\Purchasing\PurchaseOrderService;
use App\Services\Purchasing\SupplierPaymentService;
use Carbon\CarbonImmutable;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    seedRbac();

    app(FiscalCalendarService::class)->createFiscalYear('FY 2026', CarbonImmutable::parse('2026-01-01'));

    foreach ([['1150', AccountType::Asset, 'inventory'], ['1160', AccountType::Asset, 'input_vat'], ['2110', AccountType::Liability, 'accounts_payable'], ['5200', AccountType::Expense, 'inventory_adjustments'], ['1110', AccountType::Asset, 'cash'], ['1120', AccountType::Asset, 'bank'], ['1130', AccountType::Asset, 'mobile_banking']] as [$code, $type, $key]) {
        Account::factory()->create(['code' => $code, 'type' => $type])->forceFill(['system_key' => $key])->save();
    }
});

/**
 * @param  list<string>  $permissions
 */
function payerStaff(array $permissions, ?Branch $branch = null): User
{
    $role = Role::firstOrCreate(['name' => 'payer-' . md5(implode(',', $permissions)), 'guard_name' => 'web']);
    $role->syncPermissions($permissions);

    $user = User::factory()->create(['has_all_branch_access' => $branch === null]);
    $user->assignRole($role->name);

    if ($branch !== null) {
        $user->branches()->attach($branch);
    }

    return $user;
}

/**
 * @return array{supplier: Supplier, receipt: GoodsReceipt}
 */
function unpaidReceipt(string $amount = '1000', ?Branch $branch = null, ?Supplier $supplier = null): array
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
    ], payerStaff(['purchase_orders.view', 'purchase_orders.create']));
    $order = $orders->approve($order, payerStaff(['purchase_orders.view', 'purchase_orders.approve']));

    $receipt = app(GoodsReceiptService::class)->receive($order, [
        'receipt_date' => '2026-03-15',
        'supplier_invoice_number' => 'INV-' . fake()->unique()->numerify('#####'),
        'lines' => [['purchase_order_line_id' => $order->lines[0]->id, 'quantity' => '1']],
    ], payerStaff(['purchase_orders.view', 'purchase_orders.receive']));

    return ['supplier' => $supplier, 'receipt' => $receipt];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function paymentFormPayload(Supplier $supplier, string $amount, array $allocations = [], array $overrides = []): array
{
    return array_merge([
        'supplier_id' => $supplier->id,
        'branch_id' => '',
        'payment_date' => '2026-03-20',
        'method' => 'bank',
        'amount' => $amount,
        'reference' => 'CHQ-5',
        'notes' => '',
        'allocations' => $allocations,
    ], $overrides);
}

it('records a payment through the form', function (): void {
    $world = unpaidReceipt();

    $this->actingAs(payerStaff(['suppliers.manage']))
        ->post('/admin/supplier-payments', paymentFormPayload($world['supplier'], '1200', [$world['receipt']->id => '1000', '999999' => '']))
        ->assertRedirect();

    $payment = SupplierPayment::withoutBranchScope()->firstOrFail();

    expect($payment->amount)->toBe('1200.00');
    expect($payment->allocated_amount)->toBe('1000.00');
    expect($payment->unallocatedAmount())->toBe('200.00');
});

it('rejects invalid form data with field errors', function (array $overrides, string $invalidField): void {
    $world = unpaidReceipt();

    $this->actingAs(payerStaff(['suppliers.manage']))
        ->post('/admin/supplier-payments', paymentFormPayload($world['supplier'], '100', [], $overrides))
        ->assertSessionHasErrors($invalidField);

    expect(SupplierPayment::withoutBranchScope()->count())->toBe(0);
})->with([
    'missing supplier' => [['supplier_id' => ''], 'supplier_id'],
    'unknown supplier' => [['supplier_id' => 99999], 'supplier_id'],
    'wrong date format' => [['payment_date' => '20/03/2026'], 'payment_date'],
    'future date' => [['payment_date' => '2999-01-01'], 'payment_date'],
    'unknown method' => [['method' => 'barter'], 'method'],
    'missing amount' => [['amount' => ''], 'amount'],
    'text amount' => [['amount' => 'lots'], 'amount'],
    'bad allocation amount' => [['allocations' => [1 => 'lots']], 'allocations.1'],
    'unknown branch' => [['branch_id' => 99999], 'branch_id'],
]);

it('shows a service error when the allocation is more than the payment', function (): void {
    $world = unpaidReceipt();

    $this->actingAs(payerStaff(['suppliers.manage']))
        ->post('/admin/supplier-payments', paymentFormPayload($world['supplier'], '100', [$world['receipt']->id => '500']))
        ->assertSessionHas('error');

    expect(SupplierPayment::withoutBranchScope()->count())->toBe(0);
});

it('assigns an advance and voids a payment through the page', function (): void {
    $world = unpaidReceipt();
    $actor = payerStaff(['suppliers.manage']);

    $this->actingAs($actor)->post('/admin/supplier-payments', paymentFormPayload($world['supplier'], '1500', [$world['receipt']->id => '1000']));
    $payment = SupplierPayment::withoutBranchScope()->firstOrFail();

    $second = unpaidReceipt('300', null, $world['supplier']);

    $this->actingAs($actor)->get(route('admin.supplier-payments.show', $payment))
        ->assertOk()
        ->assertSee($payment->payment_number)
        ->assertSee(route('admin.supplier-payments.allocate', $payment));

    $this->actingAs($actor)->post(route('admin.supplier-payments.allocate', $payment), ['allocations' => [$second['receipt']->id => '300']])
        ->assertRedirect(route('admin.supplier-payments.show', $payment))
        ->assertSessionHas('success');

    expect($payment->fresh()->unallocatedAmount())->toBe('200.00');

    // Voiding needs a reason.
    $this->actingAs($actor)->post(route('admin.supplier-payments.void', $payment), ['reason' => ''])->assertSessionHasErrors('reason');

    $this->travelTo(CarbonImmutable::parse('2026-03-25 10:00:00'));

    $this->actingAs($actor)->post(route('admin.supplier-payments.void', $payment), ['reason' => 'Wrong supplier'])
        ->assertRedirect(route('admin.supplier-payments.show', $payment));

    expect($payment->fresh()->isVoided())->toBeTrue();
});

it('offers no way to edit or delete payments', function (): void {
    $world = unpaidReceipt();
    $actor = payerStaff(['suppliers.manage']);

    $this->actingAs($actor)->post('/admin/supplier-payments', paymentFormPayload($world['supplier'], '100'));
    $payment = SupplierPayment::withoutBranchScope()->firstOrFail();

    $this->actingAs($actor)->delete('/admin/supplier-payments/' . $payment->id)->assertStatus(405);
    $this->actingAs($actor)->put('/admin/supplier-payments/' . $payment->id, [])->assertStatus(405);
});

it('lists and filters payments', function (): void {
    $first = unpaidReceipt();
    $second = unpaidReceipt();
    $actor = payerStaff(['suppliers.manage']);
    $service = app(SupplierPaymentService::class);

    $one = $service->create(['supplier_id' => $first['supplier']->id, 'branch_id' => null, 'payment_date' => '2026-03-20', 'method' => 'cash', 'amount' => '100', 'reference' => 'AAA-1'], $actor);
    $two = $service->create(['supplier_id' => $second['supplier']->id, 'branch_id' => null, 'payment_date' => '2026-03-21', 'method' => 'bank', 'amount' => '200', 'reference' => 'BBB-2'], $actor);

    $ids = fn (string $query): array => $this->actingAs($actor)->get('/admin/supplier-payments' . $query)->viewData('payments')->pluck('id')->all();

    expect($ids(''))->toBe([$two->id, $one->id]);
    expect($ids('?method=cash'))->toBe([$one->id]);
    expect($ids('?supplier_id=' . $second['supplier']->id))->toBe([$two->id]);
    expect($ids('?search=BBB'))->toBe([$two->id]);
    expect($ids('?from=2026-03-21'))->toBe([$two->id]);
    expect($ids('?status=voided'))->toBe([]);
});

it('gives the outstanding receipts of a supplier as JSON for the payment form', function (): void {
    $branch = Branch::factory()->create();
    $headOffice = unpaidReceipt('1000');
    $branchOne = unpaidReceipt('500', $branch, $headOffice['supplier']);
    $actor = payerStaff(['suppliers.manage']);

    $response = $this->actingAs($actor)->getJson('/admin/suppliers/' . $headOffice['supplier']->id . '/outstanding-receipts')->assertOk();

    expect($response->json())->toHaveCount(1);
    expect($response->json('0.id'))->toEqual($headOffice['receipt']->id);
    expect($response->json('0.outstanding'))->toBe('1000.00');

    $branchResponse = $this->actingAs($actor)->getJson('/admin/suppliers/' . $headOffice['supplier']->id . '/outstanding-receipts?branch_id=' . $branch->id)->assertOk();

    expect($branchResponse->json('0.id'))->toEqual($branchOne['receipt']->id);

    $this->getJson('/admin/suppliers/' . $headOffice['supplier']->id . '/outstanding-receipts')->assertUnauthorized();
    $this->actingAs(payerStaff(['suppliers.view']))->getJson('/admin/suppliers/' . $headOffice['supplier']->id . '/outstanding-receipts')->assertForbidden();
});

it('shows the supplier ledger to unrestricted managers only', function (): void {
    $world = unpaidReceipt();
    $actor = payerStaff(['suppliers.manage']);

    app(SupplierPaymentService::class)->create(
        ['supplier_id' => $world['supplier']->id, 'branch_id' => null, 'payment_date' => '2026-03-20', 'method' => 'cash', 'amount' => '400', 'allocations' => [$world['receipt']->id => '400']],
        $actor
    );

    $this->actingAs($actor)
        ->get(route('admin.suppliers.ledger', ['supplier' => $world['supplier'], 'from' => '2026-01-01', 'to' => '2026-12-31']))
        ->assertOk()
        ->assertViewHas('statement', fn (array $statement): bool => $statement['closing'] === '600.00' && count($statement['rows']) === 2);

    $this->actingAs($actor)->get(route('admin.suppliers.ledger', ['supplier' => $world['supplier'], 'from' => '2026-05-01', 'to' => '2026-04-01']))
        ->assertSessionHasErrors('to');

    // Someone who only views suppliers, or is limited to a branch, does not see what the company owes.
    $this->actingAs(payerStaff(['suppliers.view']))->get(route('admin.suppliers.ledger', $world['supplier']))->assertForbidden();
    $this->actingAs(payerStaff(['suppliers.manage'], Branch::factory()->create()))->get(route('admin.suppliers.ledger', $world['supplier']))->assertForbidden();
});

it('shows the payables aging report to those who may see financial reports', function (): void {
    unpaidReceipt('1000');

    $this->actingAs(createHeadOfficeAdmin())
        ->get('/admin/reports/payables-aging?as_of=2026-12-31')
        ->assertOk()
        ->assertViewHas('report', fn (array $report): bool => $report['totals']['total'] === '1000.00' && $report['totals']['over_90'] === '1000.00');

    $this->actingAs(payerStaff(['suppliers.manage']))->get('/admin/reports/payables-aging')->assertForbidden();
});

it('keeps payments of other branches away from branch-bound staff', function (): void {
    $ownBranch = Branch::factory()->create();
    $otherBranch = Branch::factory()->create();
    $supplier = Supplier::factory()->create(['payment_terms_days' => 30]);
    $own = unpaidReceipt('500', $ownBranch, $supplier);
    $other = unpaidReceipt('500', $otherBranch, $supplier);
    $admin = createHeadOfficeAdmin();
    $service = app(SupplierPaymentService::class);

    $ownPayment = $service->create(['supplier_id' => $supplier->id, 'branch_id' => $ownBranch->id, 'payment_date' => '2026-03-20', 'method' => 'cash', 'amount' => '100', 'allocations' => [$own['receipt']->id => '100']], $admin);
    $otherPayment = $service->create(['supplier_id' => $supplier->id, 'branch_id' => $otherBranch->id, 'payment_date' => '2026-03-20', 'method' => 'cash', 'amount' => '100', 'allocations' => [$other['receipt']->id => '100']], $admin);

    $clerk = payerStaff(['suppliers.manage'], $ownBranch);

    $this->actingAs($clerk)->get('/admin/supplier-payments')
        ->assertViewHas('payments', fn ($page): bool => $page->pluck('id')->all() === [$ownPayment->id]);
    $this->actingAs($clerk)->get(route('admin.supplier-payments.show', $otherPayment))->assertNotFound();

    // Paying from the branch is possible; the branch always comes from the user's working branch.
    $this->actingAs($clerk)
        ->post('/admin/supplier-payments', paymentFormPayload($supplier, '200', [$own['receipt']->id => '200'], ['branch_id' => $otherBranch->id]))
        ->assertRedirect();

    expect(SupplierPayment::withoutBranchScope()->where('amount', '200.00')->firstOrFail()->branch_id)->toEqual($ownBranch->id);
});

it('follows the permissions of each kind of user', function (): void {
    $world = unpaidReceipt();

    $this->actingAs(payerStaff(['products.view']))->get('/admin/supplier-payments')->assertForbidden();

    // Viewing suppliers is not paying them.
    $viewer = payerStaff(['suppliers.view', 'suppliers.create', 'suppliers.update']);

    $this->actingAs($viewer)->get('/admin/supplier-payments')->assertForbidden();
    $this->actingAs($viewer)->get('/admin/supplier-payments/create')->assertForbidden();
    $this->actingAs($viewer)->post('/admin/supplier-payments', paymentFormPayload($world['supplier'], '100'))->assertForbidden();

    $manager = payerStaff(['suppliers.manage']);

    $this->actingAs($manager)->get('/admin/supplier-payments')->assertOk();
    $this->actingAs($manager)->get('/admin/supplier-payments/create')->assertOk();
});
