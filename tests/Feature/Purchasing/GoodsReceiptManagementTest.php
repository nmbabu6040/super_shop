<?php

declare(strict_types=1);

use App\Enums\AccountType;
use App\Enums\PurchaseOrderStatus;
use App\Models\Account;
use App\Models\Branch;
use App\Models\GoodsReceipt;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\StockLevel;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\FiscalCalendarService;
use App\Services\Purchasing\PurchaseOrderService;
use Carbon\CarbonImmutable;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    seedRbac();

    app(FiscalCalendarService::class)->createFiscalYear('FY 2026', CarbonImmutable::parse('2026-01-01'));

    foreach ([['1150', AccountType::Asset, 'inventory'], ['1160', AccountType::Asset, 'input_vat'], ['2110', AccountType::Liability, 'accounts_payable'], ['5200', AccountType::Expense, 'inventory_adjustments']] as [$code, $type, $key]) {
        Account::factory()->create(['code' => $code, 'type' => $type])->forceFill(['system_key' => $key])->save();
    }
});

/**
 * @param  list<string>  $permissions
 */
function receivingStaff(array $permissions, ?Branch $branch = null): User
{
    $role = Role::firstOrCreate(['name' => 'rcv-' . md5(implode(',', $permissions)), 'guard_name' => 'web']);
    $role->syncPermissions($permissions);

    $user = User::factory()->create(['has_all_branch_access' => $branch === null]);
    $user->assignRole($role->name);

    if ($branch !== null) {
        $user->branches()->attach($branch);
    }

    return $user;
}

function openOrder(?Warehouse $warehouse = null, bool $approved = true): PurchaseOrder
{
    $variant = Product::factory()->create()->defaultVariant;
    $service = app(PurchaseOrderService::class);
    $order = $service->create([
        'supplier_id' => Supplier::factory()->create()->id,
        'warehouse_id' => ($warehouse ?? Warehouse::factory()->create())->id,
        'order_date' => '2026-03-10',
        'lines' => [['variant_id' => $variant->id, 'quantity' => '10', 'unit_cost' => '20']],
    ], receivingStaff(['purchase_orders.view', 'purchase_orders.create']));

    return $approved ? $service->approve($order, receivingStaff(['purchase_orders.view', 'purchase_orders.approve'])) : $order;
}

/**
 * @return array<string, mixed>
 */
function receiptFormPayload(PurchaseOrder $order, array $overrides = []): array
{
    return array_merge([
        'receipt_date' => '2026-03-15',
        'supplier_invoice_number' => 'INV-9',
        'supplier_invoice_date' => '2026-03-14',
        'notes' => '',
        'lines' => [['purchase_order_line_id' => $order->lines()->firstOrFail()->id, 'quantity' => '10', 'batch_number' => '', 'expiry_date' => '']],
    ], $overrides);
}

it('shows the receiving form for an approved order', function (): void {
    $order = openOrder();

    $this->actingAs(receivingStaff(['purchase_orders.view', 'purchase_orders.receive']))
        ->get(route('admin.goods-receipts.create', $order))
        ->assertOk()
        ->assertSee($order->po_number);
});

it('refuses the receiving form for an order that cannot receive goods', function (): void {
    $pending = openOrder(null, false);

    $this->actingAs(receivingStaff(['purchase_orders.view', 'purchase_orders.receive']))
        ->get(route('admin.goods-receipts.create', $pending))
        ->assertSessionHas('error');
});

it('receives goods through the form', function (): void {
    $order = openOrder();

    $this->actingAs(receivingStaff(['purchase_orders.view', 'purchase_orders.receive']))
        ->post(route('admin.goods-receipts.store', $order), receiptFormPayload($order))
        ->assertRedirect();

    $receipt = GoodsReceipt::withoutBranchScope()->firstOrFail();

    expect($receipt->total)->toBe('200.00');
    expect(StockLevel::withoutBranchScope()->firstOrFail()->quantity)->toBe('10.0000');
    expect(PurchaseOrder::withoutBranchScope()->findOrFail($order->id)->status)->toBe(PurchaseOrderStatus::Received);

    $this->actingAs(receivingStaff(['purchase_orders.view']))
        ->get(route('admin.goods-receipts.show', $receipt))
        ->assertOk()
        ->assertSee($receipt->grn_number);
});

it('rejects invalid form data with field errors', function (array $overrides, string $invalidField): void {
    $order = openOrder();

    $this->actingAs(receivingStaff(['purchase_orders.view', 'purchase_orders.receive']))
        ->post(route('admin.goods-receipts.store', $order), receiptFormPayload($order, $overrides))
        ->assertSessionHasErrors($invalidField);

    expect(GoodsReceipt::withoutBranchScope()->count())->toBe(0);
})->with([
    'missing date' => [['receipt_date' => ''], 'receipt_date'],
    'wrong date format' => [['receipt_date' => '15/03/2026'], 'receipt_date'],
    'future date' => [['receipt_date' => '2999-01-01'], 'receipt_date'],
    'no lines' => [['lines' => []], 'lines'],
    'text quantity' => [['lines' => [['purchase_order_line_id' => 1, 'quantity' => 'ten']]], 'lines.0.quantity'],
    'unknown order line' => [['lines' => [['purchase_order_line_id' => 99999, 'quantity' => '1']]], 'lines.0.purchase_order_line_id'],
]);

it('shows a service error when more than the outstanding quantity is entered', function (): void {
    $order = openOrder();

    $this->actingAs(receivingStaff(['purchase_orders.view', 'purchase_orders.receive']))
        ->post(route('admin.goods-receipts.store', $order), receiptFormPayload($order, [
            'lines' => [['purchase_order_line_id' => $order->lines()->firstOrFail()->id, 'quantity' => '11']],
        ]))
        ->assertSessionHas('error');

    expect(GoodsReceipt::withoutBranchScope()->count())->toBe(0);
});

it('offers no way to edit or delete receipts', function (): void {
    $order = openOrder();
    $admin = createHeadOfficeAdmin();

    $this->actingAs($admin)->post(route('admin.goods-receipts.store', $order), receiptFormPayload($order));
    $receipt = GoodsReceipt::withoutBranchScope()->firstOrFail();

    $this->actingAs($admin)->delete('/admin/goods-receipts/' . $receipt->id)->assertStatus(405);
    $this->actingAs($admin)->put('/admin/goods-receipts/' . $receipt->id, [])->assertStatus(405);
});

it('lists and filters receipts', function (): void {
    $admin = createHeadOfficeAdmin();
    $first = openOrder();
    $second = openOrder();

    $this->actingAs($admin)->post(route('admin.goods-receipts.store', $first), receiptFormPayload($first, ['supplier_invoice_number' => 'AAA-1']));
    $this->actingAs($admin)->post(route('admin.goods-receipts.store', $second), receiptFormPayload($second, ['supplier_invoice_number' => 'BBB-2']));

    $ids = fn (string $query): array => $this->actingAs($admin)->get('/admin/goods-receipts' . $query)->viewData('receipts')->pluck('supplier_invoice_number')->all();

    expect($ids(''))->toBe(['BBB-2', 'AAA-1']);
    expect($ids('?search=AAA'))->toBe(['AAA-1']);
    expect($ids('?supplier_id=' . $second->supplier_id))->toBe(['BBB-2']);
    expect($ids('?from=2026-04-01'))->toBe([]);
});

it('keeps receipts and orders of other branches away from branch-bound staff', function (): void {
    $ownBranch = Branch::factory()->create();
    $otherBranch = Branch::factory()->create();
    $ownOrder = openOrder(Warehouse::factory()->create(['branch_id' => $ownBranch->id]));
    $otherOrder = openOrder(Warehouse::factory()->create(['branch_id' => $otherBranch->id]));
    $admin = createHeadOfficeAdmin();

    $this->actingAs($admin)->post(route('admin.goods-receipts.store', $ownOrder), receiptFormPayload($ownOrder));
    $this->actingAs($admin)->post(route('admin.goods-receipts.store', $otherOrder), receiptFormPayload($otherOrder, ['supplier_invoice_number' => 'OTHER']));

    $clerk = receivingStaff(['purchase_orders.view', 'purchase_orders.receive'], $ownBranch);
    $ownReceipt = GoodsReceipt::withoutBranchScope()->where('branch_id', $ownBranch->id)->firstOrFail();
    $otherReceipt = GoodsReceipt::withoutBranchScope()->where('branch_id', $otherBranch->id)->firstOrFail();

    $this->actingAs($clerk)->get('/admin/goods-receipts')
        ->assertViewHas('receipts', fn ($page): bool => $page->pluck('id')->all() === [$ownReceipt->id]);
    $this->actingAs($clerk)->get(route('admin.goods-receipts.show', $otherReceipt))->assertNotFound();
    $this->actingAs($clerk)->get(route('admin.goods-receipts.create', $otherOrder))->assertNotFound();
});

it('follows the permissions of each kind of user', function (): void {
    $order = openOrder();

    $this->actingAs(receivingStaff(['products.view']))->get('/admin/goods-receipts')->assertForbidden();

    // Looking at orders is not receiving goods.
    $viewer = receivingStaff(['purchase_orders.view']);

    $this->actingAs($viewer)->get('/admin/goods-receipts')->assertOk();
    $this->actingAs($viewer)->get(route('admin.goods-receipts.create', $order))->assertForbidden();
    $this->actingAs($viewer)->post(route('admin.goods-receipts.store', $order), receiptFormPayload($order))->assertForbidden();

    // Receiving without being allowed to look at orders is refused too.
    $this->actingAs(receivingStaff(['purchase_orders.receive']))->get(route('admin.goods-receipts.create', $order))->assertForbidden();
});

it('shows the receipts and the receive button on the order page', function (): void {
    $order = openOrder();
    $receiver = receivingStaff(['purchase_orders.view', 'purchase_orders.receive']);

    $this->actingAs($receiver)->get(route('admin.purchase-orders.show', $order))
        ->assertOk()
        ->assertSee(route('admin.goods-receipts.create', $order));

    $this->actingAs($receiver)->post(route('admin.goods-receipts.store', $order), receiptFormPayload($order));
    $receipt = GoodsReceipt::withoutBranchScope()->firstOrFail();

    $this->actingAs($receiver)->get(route('admin.purchase-orders.show', $order))
        ->assertOk()
        ->assertSee($receipt->grn_number)
        ->assertDontSee(route('admin.goods-receipts.create', $order));
});
