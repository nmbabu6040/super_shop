<?php

declare(strict_types=1);

use App\Enums\AccountType;
use App\Enums\JournalEntryStatus;
use App\Models\Account;
use App\Models\Branch;
use App\Models\GoodsReceipt;
use App\Models\Product;
use App\Models\PurchaseReturn;
use App\Models\StockLevel;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\FiscalCalendarService;
use App\Services\Purchasing\GoodsReceiptService;
use App\Services\Purchasing\PurchaseOrderService;
use App\Services\Purchasing\PurchaseReturnService;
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
function returnStaff(array $permissions, ?Branch $branch = null): User
{
    $role = Role::firstOrCreate(['name' => 'ret-' . md5(implode(',', $permissions)), 'guard_name' => 'web']);
    $role->syncPermissions($permissions);

    $user = User::factory()->create(['has_all_branch_access' => $branch === null]);
    $user->assignRole($role->name);

    if ($branch !== null) {
        $user->branches()->attach($branch);
    }

    return $user;
}

function receivedForReturn(?Branch $branch = null): GoodsReceipt
{
    $supplier = Supplier::factory()->create(['payment_terms_days' => 30]);
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch?->id]);
    $variant = Product::factory()->create()->defaultVariant;
    $orders = app(PurchaseOrderService::class);

    $order = $orders->create([
        'supplier_id' => $supplier->id,
        'warehouse_id' => $warehouse->id,
        'order_date' => '2026-03-10',
        'lines' => [['variant_id' => $variant->id, 'quantity' => '10', 'unit_cost' => '20', 'tax_rate' => '0']],
    ], returnStaff(['purchase_orders.view', 'purchase_orders.create']));
    $order = $orders->approve($order, returnStaff(['purchase_orders.view', 'purchase_orders.approve']));

    return app(GoodsReceiptService::class)->receive($order, [
        'receipt_date' => '2026-03-15',
        'supplier_invoice_number' => 'INV-' . fake()->unique()->numerify('#####'),
        'lines' => [['purchase_order_line_id' => $order->lines[0]->id, 'quantity' => '10']],
    ], returnStaff(['purchase_orders.view', 'purchase_orders.receive']));
}

/**
 * @return array<string, mixed>
 */
function returnFormPayload(GoodsReceipt $receipt, array $overrides = []): array
{
    return array_merge([
        'return_date' => '2026-03-20',
        'reason' => 'Damaged on arrival',
        'notes' => '',
        'lines' => [['goods_receipt_line_id' => $receipt->lines()->firstOrFail()->id, 'quantity' => '4']],
    ], $overrides);
}

function pendingReturn(GoodsReceipt $receipt, ?User $maker = null): PurchaseReturn
{
    return app(PurchaseReturnService::class)->create($receipt, [
        'return_date' => '2026-03-20',
        'reason' => 'Damaged',
        'lines' => [['goods_receipt_line_id' => $receipt->lines()->firstOrFail()->id, 'quantity' => '2']],
    ], $maker ?? returnStaff(['purchase_returns.view', 'purchase_returns.create']));
}

it('shows the return form for a receipt', function (): void {
    $receipt = receivedForReturn();

    $this->actingAs(returnStaff(['purchase_returns.view', 'purchase_returns.create']))
        ->get(route('admin.purchase-returns.create', $receipt))
        ->assertOk()
        ->assertSee($receipt->grn_number);
});

it('submits a return as pending through the form', function (): void {
    $receipt = receivedForReturn();

    $this->actingAs(returnStaff(['purchase_returns.view', 'purchase_returns.create']))
        ->post(route('admin.purchase-returns.store', $receipt), returnFormPayload($receipt))
        ->assertRedirect();

    $return = PurchaseReturn::withoutBranchScope()->with('lines')->firstOrFail();

    expect($return->status)->toBe(JournalEntryStatus::Pending);
    expect($return->total)->toBe('80.00');
    expect($return->lines)->toHaveCount(1);
    expect(StockLevel::withoutBranchScope()->firstOrFail()->quantity)->toBe('10.0000');
});

it('rejects invalid form data with field errors', function (array $overrides, string $invalidField): void {
    $receipt = receivedForReturn();

    $this->actingAs(returnStaff(['purchase_returns.view', 'purchase_returns.create']))
        ->post(route('admin.purchase-returns.store', $receipt), returnFormPayload($receipt, $overrides))
        ->assertSessionHasErrors($invalidField);

    expect(PurchaseReturn::withoutBranchScope()->count())->toBe(0);
})->with([
    'missing date' => [['return_date' => ''], 'return_date'],
    'wrong date format' => [['return_date' => '20/03/2026'], 'return_date'],
    'future date' => [['return_date' => '2999-01-01'], 'return_date'],
    'missing reason' => [['reason' => ''], 'reason'],
    'no lines' => [['lines' => []], 'lines'],
    'text quantity' => [['lines' => [['goods_receipt_line_id' => 1, 'quantity' => 'four']]], 'lines.0.quantity'],
    'unknown line' => [['lines' => [['goods_receipt_line_id' => 99999, 'quantity' => '1']]], 'lines.0.goods_receipt_line_id'],
]);

it('shows a service error when more than the receipt allows is returned', function (): void {
    $receipt = receivedForReturn();

    $this->actingAs(returnStaff(['purchase_returns.view', 'purchase_returns.create']))
        ->post(route('admin.purchase-returns.store', $receipt), returnFormPayload($receipt, [
            'lines' => [['goods_receipt_line_id' => $receipt->lines()->firstOrFail()->id, 'quantity' => '11']],
        ]))
        ->assertSessionHas('error');

    expect(PurchaseReturn::withoutBranchScope()->count())->toBe(0);
});

it('approves and rejects through the page', function (): void {
    $receipt = receivedForReturn();
    $maker = returnStaff(['purchase_returns.view', 'purchase_returns.create', 'purchase_returns.approve']);
    $checker = returnStaff(['purchase_returns.view', 'purchase_returns.approve', 'purchase_returns.reject']);

    $toApprove = pendingReturn($receipt, $maker);
    $toReject = pendingReturn($receipt, $maker);

    // The creator cannot approve their own return.
    $this->actingAs($maker)->post(route('admin.purchase-returns.approve', $toApprove))->assertSessionHas('error');

    $this->actingAs($checker)->post(route('admin.purchase-returns.approve', $toApprove))
        ->assertRedirect(route('admin.purchase-returns.show', $toApprove))
        ->assertSessionHas('success');

    expect(PurchaseReturn::withoutBranchScope()->findOrFail($toApprove->id)->status)->toBe(JournalEntryStatus::Posted);
    expect(StockLevel::withoutBranchScope()->firstOrFail()->quantity)->toBe('8.0000');

    // Rejecting needs a reason.
    $this->actingAs($checker)->post(route('admin.purchase-returns.reject', $toReject), ['reason' => ''])->assertSessionHasErrors('reason');
    $this->actingAs($checker)->post(route('admin.purchase-returns.reject', $toReject), ['reason' => 'Not agreed'])
        ->assertRedirect(route('admin.purchase-returns.show', $toReject));

    expect(PurchaseReturn::withoutBranchScope()->findOrFail($toReject->id)->status)->toBe(JournalEntryStatus::Rejected);

    $this->actingAs($checker)->get(route('admin.purchase-returns.show', $toApprove))->assertOk()->assertSee($toApprove->return_number);
});

it('offers no way to edit or delete returns', function (): void {
    $return = pendingReturn(receivedForReturn());
    $admin = createHeadOfficeAdmin();

    $this->actingAs($admin)->delete('/admin/purchase-returns/' . $return->id)->assertStatus(405);
    $this->actingAs($admin)->put('/admin/purchase-returns/' . $return->id, [])->assertStatus(405);
});

it('lists and filters returns', function (): void {
    $first = pendingReturn(receivedForReturn());
    $secondReceipt = receivedForReturn();
    $second = pendingReturn($secondReceipt);
    $admin = createHeadOfficeAdmin();

    $ids = fn (string $query): array => $this->actingAs($admin)->get('/admin/purchase-returns' . $query)->viewData('returns')->pluck('id')->all();

    expect($ids(''))->toBe([$second->id, $first->id]);
    expect($ids('?supplier_id=' . $secondReceipt->supplier_id))->toBe([$second->id]);
    expect($ids('?status=posted'))->toBe([]);
    expect($ids('?search=' . $first->return_number))->toBe([$first->id]);
    expect($ids('?from=2026-04-01'))->toBe([]);
});

it('keeps returns and receipts of other branches away from branch-bound staff', function (): void {
    $ownBranch = Branch::factory()->create();
    $otherBranch = Branch::factory()->create();
    $ownReceipt = receivedForReturn($ownBranch);
    $otherReceipt = receivedForReturn($otherBranch);
    $own = pendingReturn($ownReceipt);
    $other = pendingReturn($otherReceipt);

    $clerk = returnStaff(['purchase_returns.view', 'purchase_returns.create'], $ownBranch);

    $this->actingAs($clerk)->get('/admin/purchase-returns')
        ->assertViewHas('returns', fn ($page): bool => $page->pluck('id')->all() === [$own->id]);
    $this->actingAs($clerk)->get(route('admin.purchase-returns.show', $other))->assertNotFound();
    $this->actingAs($clerk)->get(route('admin.purchase-returns.create', $otherReceipt))->assertNotFound();
});

it('follows the permissions of each kind of user', function (): void {
    $receipt = receivedForReturn();
    $return = pendingReturn($receipt);

    $this->actingAs(returnStaff(['products.view']))->get('/admin/purchase-returns')->assertForbidden();

    $viewer = returnStaff(['purchase_returns.view']);

    $this->actingAs($viewer)->get('/admin/purchase-returns')->assertOk();
    $this->actingAs($viewer)->get(route('admin.purchase-returns.create', $receipt))->assertForbidden();
    $this->actingAs($viewer)->post(route('admin.purchase-returns.store', $receipt), returnFormPayload($receipt))->assertForbidden();
    $this->actingAs($viewer)->post(route('admin.purchase-returns.approve', $return))->assertForbidden();
    $this->actingAs($viewer)->post(route('admin.purchase-returns.reject', $return), ['reason' => 'x'])->assertForbidden();
});

it('shows the return button and the returns on the receipt page', function (): void {
    $receipt = receivedForReturn();
    $user = returnStaff(['purchase_orders.view', 'purchase_returns.view', 'purchase_returns.create']);

    $this->actingAs($user)->get(route('admin.goods-receipts.show', $receipt))
        ->assertOk()
        ->assertSee(route('admin.purchase-returns.create', $receipt));

    $return = pendingReturn($receipt, $user);

    $this->actingAs($user)->get(route('admin.goods-receipts.show', $receipt))
        ->assertOk()
        ->assertSee($return->return_number);

    // Without the permission there is no button.
    $this->actingAs(returnStaff(['purchase_orders.view']))->get(route('admin.goods-receipts.show', $receipt))
        ->assertOk()
        ->assertDontSee(route('admin.purchase-returns.create', $receipt));
});
