<?php

declare(strict_types=1);

use App\Enums\PurchaseOrderStatus;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\TaxRate;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Purchasing\PurchaseOrderService;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    seedRbac();
});

/**
 * @param  list<string>  $permissions
 */
function purchaseStaff(array $permissions, ?Branch $branch = null): User
{
    $role = Role::firstOrCreate(['name' => 'po-' . md5(implode(',', $permissions)), 'guard_name' => 'web']);
    $role->syncPermissions($permissions);

    $user = User::factory()->create(['has_all_branch_access' => $branch === null]);
    $user->assignRole($role->name);

    if ($branch !== null) {
        $user->branches()->attach($branch);
    }

    return $user;
}

/**
 * @return array<string, mixed>
 */
function purchaseFormPayload(Supplier $supplier, Warehouse $warehouse, int $variantId, array $overrides = []): array
{
    return array_merge([
        'supplier_id' => $supplier->id,
        'warehouse_id' => $warehouse->id,
        'order_date' => '2026-03-10',
        'expected_date' => '2026-03-20',
        'notes' => 'Weekly order',
        'lines' => [['variant_id' => $variantId, 'quantity' => '10', 'unit_cost' => '100', 'discount_amount' => '', 'tax_rate' => '']],
    ], $overrides);
}

function makeOrder(Warehouse $warehouse, Supplier $supplier, int $variantId, ?User $creator = null): PurchaseOrder
{
    return app(PurchaseOrderService::class)->create([
        'supplier_id' => $supplier->id,
        'warehouse_id' => $warehouse->id,
        'order_date' => '2026-03-10',
        'lines' => [['variant_id' => $variantId, 'quantity' => '2', 'unit_cost' => '10']],
    ], $creator ?? purchaseStaff(['purchase_orders.view', 'purchase_orders.create']));
}

it('submits an order as pending through the form', function (): void {
    $warehouse = Warehouse::factory()->create();
    $supplier = Supplier::factory()->create();
    $variantId = Product::factory()->create()->defaultVariant->id;

    $this->actingAs(purchaseStaff(['purchase_orders.view', 'purchase_orders.create']))
        ->post('/admin/purchase-orders', purchaseFormPayload($supplier, $warehouse, $variantId))
        ->assertRedirect();

    $order = PurchaseOrder::withoutBranchScope()->with('lines')->firstOrFail();

    expect($order->status)->toBe(PurchaseOrderStatus::Pending);
    expect($order->total)->toBe('1000.00');
    expect($order->lines)->toHaveCount(1);
});

it('rejects invalid form data with field errors', function (array $overrides, string $invalidField): void {
    $warehouse = Warehouse::factory()->create();
    $supplier = Supplier::factory()->create();
    $variantId = Product::factory()->create()->defaultVariant->id;

    $this->actingAs(createHeadOfficeAdmin())
        ->post('/admin/purchase-orders', purchaseFormPayload($supplier, $warehouse, $variantId, $overrides))
        ->assertSessionHasErrors($invalidField);

    expect(PurchaseOrder::withoutBranchScope()->count())->toBe(0);
})->with([
    'missing supplier' => [['supplier_id' => ''], 'supplier_id'],
    'unknown supplier' => [['supplier_id' => 99999], 'supplier_id'],
    'missing warehouse' => [['warehouse_id' => ''], 'warehouse_id'],
    'wrong date format' => [['order_date' => '10/03/2026'], 'order_date'],
    'future order date' => [['order_date' => '2999-01-01'], 'order_date'],
    'expected before order' => [['expected_date' => '2026-03-01'], 'expected_date'],
    'no lines' => [['lines' => []], 'lines'],
    'unknown product' => [['lines' => [['variant_id' => 99999, 'quantity' => '1', 'unit_cost' => '1']]], 'lines.0.variant_id'],
    'text quantity' => [['lines' => [['variant_id' => 1, 'quantity' => 'ten', 'unit_cost' => '1']]], 'lines.0.quantity'],
    'missing cost' => [['lines' => [['variant_id' => 1, 'quantity' => '1', 'unit_cost' => '']]], 'lines.0.unit_cost'],
]);

it('shows a service error for rule violations of the form', function (): void {
    $warehouse = Warehouse::factory()->create();
    $supplier = Supplier::factory()->create(['is_active' => false]);
    $variantId = Product::factory()->create()->defaultVariant->id;

    $this->actingAs(createHeadOfficeAdmin())
        ->post('/admin/purchase-orders', purchaseFormPayload($supplier, $warehouse, $variantId))
        ->assertSessionHas('error');

    expect(PurchaseOrder::withoutBranchScope()->count())->toBe(0);
});

it('approves, rejects and cancels through the page', function (): void {
    $warehouse = Warehouse::factory()->create();
    $supplier = Supplier::factory()->create();
    $variantId = Product::factory()->create()->defaultVariant->id;
    $maker = purchaseStaff(['purchase_orders.view', 'purchase_orders.create', 'purchase_orders.approve']);
    $checker = purchaseStaff(['purchase_orders.view', 'purchase_orders.approve', 'purchase_orders.reject', 'purchase_orders.update']);

    $toApprove = makeOrder($warehouse, $supplier, $variantId, $maker);
    $toReject = makeOrder($warehouse, $supplier, $variantId, $maker);

    // The creator cannot approve their own order.
    $this->actingAs($maker)->post(route('admin.purchase-orders.approve', $toApprove))->assertSessionHas('error');

    $this->actingAs($checker)->post(route('admin.purchase-orders.approve', $toApprove))
        ->assertRedirect(route('admin.purchase-orders.show', $toApprove))
        ->assertSessionHas('success');

    expect(PurchaseOrder::withoutBranchScope()->findOrFail($toApprove->id)->status)->toBe(PurchaseOrderStatus::Approved);

    // Rejecting needs a reason.
    $this->actingAs($checker)->post(route('admin.purchase-orders.reject', $toReject), ['reason' => ''])->assertSessionHasErrors('reason');
    $this->actingAs($checker)->post(route('admin.purchase-orders.reject', $toReject), ['reason' => 'Too expensive'])
        ->assertRedirect(route('admin.purchase-orders.show', $toReject));

    expect(PurchaseOrder::withoutBranchScope()->findOrFail($toReject->id)->status)->toBe(PurchaseOrderStatus::Rejected);

    // Cancelling an approved order needs a reason too.
    $this->actingAs($checker)->post(route('admin.purchase-orders.cancel', $toApprove), ['reason' => ''])->assertSessionHasErrors('reason');
    $this->actingAs($checker)->post(route('admin.purchase-orders.cancel', $toApprove), ['reason' => 'Changed our mind'])
        ->assertRedirect(route('admin.purchase-orders.show', $toApprove));

    expect(PurchaseOrder::withoutBranchScope()->findOrFail($toApprove->id)->status)->toBe(PurchaseOrderStatus::Cancelled);

    $this->actingAs($checker)->get(route('admin.purchase-orders.show', $toApprove))->assertOk()->assertSee($toApprove->po_number);
});

it('offers no way to edit or delete orders', function (): void {
    $order = makeOrder(Warehouse::factory()->create(), Supplier::factory()->create(), Product::factory()->create()->defaultVariant->id);
    $admin = createHeadOfficeAdmin();

    $this->actingAs($admin)->delete('/admin/purchase-orders/' . $order->id)->assertStatus(405);
    $this->actingAs($admin)->put('/admin/purchase-orders/' . $order->id, [])->assertStatus(405);
});

it('lists and filters orders', function (): void {
    $warehouse = Warehouse::factory()->create();
    $supplierA = Supplier::factory()->create();
    $supplierB = Supplier::factory()->create();
    $variantId = Product::factory()->create()->defaultVariant->id;

    $first = makeOrder($warehouse, $supplierA, $variantId);
    $second = makeOrder($warehouse, $supplierB, $variantId);
    $admin = createHeadOfficeAdmin();

    $ids = fn (string $query): array => $this->actingAs($admin)->get('/admin/purchase-orders' . $query)->viewData('orders')->pluck('id')->all();

    expect($ids(''))->toBe([$second->id, $first->id]);
    expect($ids('?supplier_id=' . $supplierA->id))->toBe([$first->id]);
    expect($ids('?status=approved'))->toBe([]);
    expect($ids('?search=' . $second->po_number))->toBe([$second->id]);
    expect($ids('?from=2026-04-01'))->toBe([]);
});

it('keeps orders of other branches away from branch-bound staff', function (): void {
    $ownBranch = Branch::factory()->create();
    $otherBranch = Branch::factory()->create();
    $ownWarehouse = Warehouse::factory()->create(['branch_id' => $ownBranch->id]);
    $otherWarehouse = Warehouse::factory()->create(['branch_id' => $otherBranch->id]);
    $supplier = Supplier::factory()->create();
    $variantId = Product::factory()->create()->defaultVariant->id;

    $own = makeOrder($ownWarehouse, $supplier, $variantId);
    $other = makeOrder($otherWarehouse, $supplier, $variantId);

    $clerk = purchaseStaff(['purchase_orders.view', 'purchase_orders.create'], $ownBranch);

    $this->actingAs($clerk)->get('/admin/purchase-orders')
        ->assertViewHas('orders', fn ($page): bool => $page->pluck('id')->all() === [$own->id]);
    $this->actingAs($clerk)->get(route('admin.purchase-orders.show', $other))->assertNotFound();

    // Ordering for the other branch's warehouse is refused with a field error.
    $this->actingAs($clerk)
        ->post('/admin/purchase-orders', purchaseFormPayload($supplier, $otherWarehouse, $variantId))
        ->assertSessionHasErrors('warehouse_id');
});

it('follows the permissions of each kind of user', function (): void {
    $order = makeOrder(Warehouse::factory()->create(), Supplier::factory()->create(), Product::factory()->create()->defaultVariant->id);

    $this->actingAs(purchaseStaff(['products.view']))->get('/admin/purchase-orders')->assertForbidden();

    $viewer = purchaseStaff(['purchase_orders.view']);

    $this->actingAs($viewer)->get('/admin/purchase-orders')->assertOk();
    $this->actingAs($viewer)->get('/admin/purchase-orders/create')->assertForbidden();
    $this->actingAs($viewer)->post(route('admin.purchase-orders.approve', $order))->assertForbidden();
    $this->actingAs($viewer)->post(route('admin.purchase-orders.reject', $order), ['reason' => 'x'])->assertForbidden();
    $this->actingAs($viewer)->post(route('admin.purchase-orders.cancel', $order), ['reason' => 'x'])->assertForbidden();

    $this->actingAs(purchaseStaff(['purchase_orders.view', 'purchase_orders.create']))->get('/admin/purchase-orders/create')->assertOk();
});

it('searches variants for the order form with cost and VAT rate, for order creators only', function (): void {
    $product = Product::factory()->create([
        'name' => ['en' => 'Miniket Rice', 'bn' => 'মিনিকেট চাল'],
        'tax_rate_id' => TaxRate::factory()->create(['rate' => '5.00'])->id,
    ]);
    $product->defaultVariant->update(['sku' => 'RICE-5KG', 'cost_price' => '300.00']);
    ProductBarcode::query()->create(['variant_id' => $product->defaultVariant->id, 'barcode' => '4006381333931', 'type' => 'ean13', 'is_primary' => true]);
    Product::factory()->create(['name' => ['en' => 'Sugar']]);

    $creator = purchaseStaff(['purchase_orders.view', 'purchase_orders.create']);

    foreach (['Miniket', 'মিনিকেট', 'RICE-5', '40063813'] as $term) {
        $response = $this->actingAs($creator)->getJson('/admin/purchase-variants/search?q=' . urlencode($term))->assertOk();

        expect($response->json())->toHaveCount(1);
        expect($response->json('0.id'))->toEqual($product->defaultVariant->id);
        expect($response->json('0.cost_price'))->toBe('300.0000');
        expect($response->json('0.tax_rate'))->toBe('5.00');
    }

    expect($this->actingAs($creator)->getJson('/admin/purchase-variants/search?q=a')->json())->toBe([]);
    expect($this->actingAs($creator)->getJson('/admin/purchase-variants/search?q=' . urlencode('%%'))->json())->toBe([]);

    // Costs are not for everyone who can merely look at products.
    $this->getJson('/admin/purchase-variants/search?q=Miniket')->assertUnauthorized();
    $this->actingAs(purchaseStaff(['products.view']))->getJson('/admin/purchase-variants/search?q=Miniket')->assertForbidden();
    $this->actingAs(purchaseStaff(['purchase_orders.view']))->getJson('/admin/purchase-variants/search?q=Miniket')->assertForbidden();
});
