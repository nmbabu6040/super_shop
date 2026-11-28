<?php

declare(strict_types=1);

use App\Enums\PurchaseOrderStatus;
use App\Enums\RoleName;
use App\Exceptions\BranchAccessDeniedException;
use App\Exceptions\BusinessRuleException;
use App\Models\Branch;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\TaxRate;
use App\Models\Warehouse;
use App\Services\Purchasing\PurchaseOrderService;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    seedRbac();
});

/**
 * @return array{branch: Branch, warehouse: Warehouse, supplier: Supplier, variant: App\Models\ProductVariant}
 */
function purchaseWorld(): array
{
    $branch = Branch::factory()->create();

    return [
        'branch' => $branch,
        'warehouse' => Warehouse::factory()->create(['branch_id' => $branch->id]),
        'supplier' => Supplier::factory()->create(),
        'variant' => Product::factory()->create()->defaultVariant,
    ];
}

/**
 * @param  array<int, array<string, mixed>>  $lines
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function purchaseData(array $world, array $lines, array $overrides = []): array
{
    return array_merge([
        'supplier_id' => $world['supplier']->id,
        'warehouse_id' => $world['warehouse']->id,
        'order_date' => '2026-03-10',
        'expected_date' => '2026-03-20',
        'notes' => 'Weekly order',
        'lines' => $lines,
    ], $overrides);
}

/**
 * Builds the invalid request of a named scenario (datasets hold names, not closures).
 *
 * @return array<string, mixed>
 */
function invalidPurchaseData(string $scenario): array
{
    $world = purchaseWorld();
    $line = ['variant_id' => $world['variant']->id, 'quantity' => '10', 'unit_cost' => '5'];

    return match ($scenario) {
        'an unknown supplier' => purchaseData($world, [$line], ['supplier_id' => 999999]),
        'a deleted supplier' => (function () use ($world, $line): array {
            $world['supplier']->delete();

            return purchaseData($world, [$line]);
        })(),
        'an inactive supplier' => (function () use ($world, $line): array {
            $world['supplier']->update(['is_active' => false]);

            return purchaseData($world, [$line]);
        })(),
        'an unknown warehouse' => purchaseData($world, [$line], ['warehouse_id' => 999999]),
        'an inactive warehouse' => (function () use ($world, $line): array {
            $world['warehouse']->update(['is_active' => false]);

            return purchaseData($world, [$line]);
        })(),
        'no lines' => purchaseData($world, []),
        'an unknown variant' => purchaseData($world, [[...$line, 'variant_id' => 999999]]),
        'zero quantity' => purchaseData($world, [[...$line, 'quantity' => '0']]),
        'text quantity' => purchaseData($world, [[...$line, 'quantity' => 'ten']]),
        'zero cost' => purchaseData($world, [[...$line, 'unit_cost' => '0']]),
        'negative cost' => purchaseData($world, [[...$line, 'unit_cost' => '-5']]),
        'a bad discount' => purchaseData($world, [[...$line, 'discount_amount' => 'lots']]),
        'a discount above the line amount' => purchaseData($world, [[...$line, 'discount_amount' => '50.01']]),
        'a tax rate above 100' => purchaseData($world, [[...$line, 'tax_rate' => '100.01']]),
        'a bad tax rate' => purchaseData($world, [[...$line, 'tax_rate' => 'high']]),
        'the same product twice' => purchaseData($world, [$line, $line]),
        'an expected date before the order date' => purchaseData($world, [$line], ['expected_date' => '2026-03-01']),
        'a future order date' => purchaseData($world, [$line], ['order_date' => CarbonImmutable::today()->addDay()->format('Y-m-d')]),
        'an impossible date' => purchaseData($world, [$line], ['order_date' => '2026-02-31']),
    };
}

it('records a pending order and works out every amount itself', function (): void {
    $world = purchaseWorld();
    $taxedProduct = Product::factory()->create(['tax_rate_id' => TaxRate::factory()->create(['rate' => '5.00'])->id]);
    $maker = createStaffWithRole(RoleName::InventoryManager);

    $order = app(PurchaseOrderService::class)->create(purchaseData($world, [
        // 1000.00 gross - 50.00 discount = 950.00 taxable; 15% = 142.50 VAT.
        ['variant_id' => $world['variant']->id, 'quantity' => '10', 'unit_cost' => '100', 'discount_amount' => '50', 'tax_rate' => '15'],
        // 3 x 10.3333 = 30.9999 -> 31.00; the product's own 5% = 1.55 VAT.
        ['variant_id' => $taxedProduct->defaultVariant->id, 'quantity' => '3', 'unit_cost' => '10.3333'],
    ]), $maker);

    expect($order->status)->toBe(PurchaseOrderStatus::Pending);
    expect($order->po_number)->toMatch('/^PO-.+-2026-000001$/');
    expect($order->created_by)->toEqual($maker->id);
    expect($order->branch_id)->toEqual($world['branch']->id);
    expect($order->lines)->toHaveCount(2);

    expect($order->lines[0]->gross_amount)->toBe('1000.00');
    expect($order->lines[0]->tax_amount)->toBe('142.50');
    expect($order->lines[0]->line_total)->toBe('1092.50');
    expect($order->lines[1]->gross_amount)->toBe('31.00');
    expect($order->lines[1]->tax_rate)->toBe('5.00');
    expect($order->lines[1]->tax_amount)->toBe('1.55');
    expect($order->lines[1]->line_total)->toBe('32.55');
    expect($order->lines[1]->received_quantity)->toBe('0.0000');

    expect($order->subtotal)->toBe('1031.00');
    expect($order->discount_total)->toBe('50.00');
    expect($order->tax_total)->toBe('144.05');
    expect($order->total)->toBe('1125.05');
});

it('rejects invalid orders and stores nothing', function (string $scenario): void {
    $data = invalidPurchaseData($scenario);

    expect(fn () => app(PurchaseOrderService::class)->create($data, createStaffWithRole(RoleName::InventoryManager)))
        ->toThrow(BusinessRuleException::class);

    expect(PurchaseOrder::withoutBranchScope()->count())->toBe(0);
})->with([
    'an unknown supplier',
    'a deleted supplier',
    'an inactive supplier',
    'an unknown warehouse',
    'an inactive warehouse',
    'no lines',
    'an unknown variant',
    'zero quantity',
    'text quantity',
    'zero cost',
    'negative cost',
    'a bad discount',
    'a discount above the line amount',
    'a tax rate above 100',
    'a bad tax rate',
    'the same product twice',
    'an expected date before the order date',
    'a future order date',
    'an impossible date',
]);

it('numbers orders per branch and year', function (): void {
    $branch = Branch::factory()->create(['code' => 'BR-9']);
    $branchWarehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $central = Warehouse::factory()->central()->create();
    $world = purchaseWorld();
    $service = app(PurchaseOrderService::class);
    $maker = createStaffWithRole(RoleName::InventoryManager);
    $line = ['variant_id' => $world['variant']->id, 'quantity' => '1', 'unit_cost' => '5'];

    expect($service->create(purchaseData($world, [$line], ['warehouse_id' => $branchWarehouse->id]), $maker)->po_number)->toBe('PO-BR-9-2026-000001');
    expect($service->create(purchaseData($world, [$line], ['warehouse_id' => $branchWarehouse->id]), $maker)->po_number)->toBe('PO-BR-9-2026-000002');
    expect($service->create(purchaseData($world, [$line], ['warehouse_id' => $central->id]), $maker)->po_number)->toBe('PO-HO-2026-000001');
});

it('needs another person to approve, except for a super administrator', function (): void {
    $world = purchaseWorld();
    $service = app(PurchaseOrderService::class);
    $maker = createStaffWithRole(RoleName::InventoryManager);
    $data = purchaseData($world, [['variant_id' => $world['variant']->id, 'quantity' => '1', 'unit_cost' => '5']]);

    $order = $service->create($data, $maker);

    expect(fn () => $service->approve($order, $maker))->toThrow(BusinessRuleException::class);
    expect(PurchaseOrder::withoutBranchScope()->findOrFail($order->id)->status)->toBe(PurchaseOrderStatus::Pending);

    $approved = $service->approve($order, createStaffWithRole(RoleName::InventoryManager));

    expect($approved->status)->toBe(PurchaseOrderStatus::Approved);
    expect($approved->reviewed_at)->not->toBeNull();

    // Approving twice is refused.
    expect(fn () => $service->approve($order, createStaffWithRole(RoleName::InventoryManager)))->toThrow(BusinessRuleException::class);

    $owner = createStaffWithRole(RoleName::SuperAdmin);

    expect($service->approve($service->create($data, $owner), $owner)->status)->toBe(PurchaseOrderStatus::Approved);
});

it('rejects an order with a reason', function (): void {
    $world = purchaseWorld();
    $service = app(PurchaseOrderService::class);
    $order = $service->create(purchaseData($world, [['variant_id' => $world['variant']->id, 'quantity' => '1', 'unit_cost' => '5']]), createStaffWithRole(RoleName::InventoryManager));
    $checker = createStaffWithRole(RoleName::InventoryManager);

    $rejected = $service->reject($order, $checker, 'Too expensive');

    expect($rejected->status)->toBe(PurchaseOrderStatus::Rejected);
    expect($rejected->rejection_reason)->toBe('Too expensive');
    expect(fn () => $service->approve($order, $checker))->toThrow(BusinessRuleException::class);
    expect(fn () => $service->cancel($order, $checker, 'x'))->toThrow(BusinessRuleException::class);
});

it('cancels only approved orders that received nothing', function (): void {
    $world = purchaseWorld();
    $service = app(PurchaseOrderService::class);
    $maker = createStaffWithRole(RoleName::InventoryManager);
    $checker = createStaffWithRole(RoleName::InventoryManager);
    $data = purchaseData($world, [['variant_id' => $world['variant']->id, 'quantity' => '4', 'unit_cost' => '5']]);

    // A pending order cannot be cancelled (it can be rejected).
    $pending = $service->create($data, $maker);

    expect(fn () => $service->cancel($pending, $checker, 'Changed our mind'))->toThrow(BusinessRuleException::class);

    $approved = $service->approve($pending, $checker);
    $cancelled = $service->cancel($approved, $checker, 'Changed our mind');

    expect($cancelled->status)->toBe(PurchaseOrderStatus::Cancelled);
    expect($cancelled->cancellation_reason)->toBe('Changed our mind');
    expect($cancelled->cancelled_by)->toEqual($checker->id);

    // Once goods were received against an order it can no longer be cancelled.
    $received = $service->approve($service->create($data, $maker), $checker);
    $received->lines()->firstOrFail()->forceFill(['received_quantity' => '1'])->save();

    expect(fn () => $service->cancel($received, $checker, 'Too late'))->toThrow(BusinessRuleException::class);
    expect(PurchaseOrder::withoutBranchScope()->findOrFail($received->id)->status)->toBe(PurchaseOrderStatus::Approved);
});

it('never changes the contents of an order or deletes it', function (): void {
    $world = purchaseWorld();
    $order = app(PurchaseOrderService::class)->create(
        purchaseData($world, [['variant_id' => $world['variant']->id, 'quantity' => '4', 'unit_cost' => '5']]),
        createStaffWithRole(RoleName::InventoryManager)
    );
    $line = $order->lines()->firstOrFail();

    expect(fn () => $order->update(['notes' => 'changed']))->toThrow(LogicException::class);
    expect(fn () => $order->update(['total' => '1.00']))->toThrow(LogicException::class);
    expect(fn () => $order->delete())->toThrow(LogicException::class);
    expect(fn () => $line->update(['quantity' => '99']))->toThrow(LogicException::class);
    expect(fn () => $line->delete())->toThrow(LogicException::class);
});

it('lets branch-bound staff order only for their own branch', function (): void {
    $ownBranch = Branch::factory()->create();
    $otherBranch = Branch::factory()->create();
    $ownWarehouse = Warehouse::factory()->create(['branch_id' => $ownBranch->id]);
    $otherWarehouse = Warehouse::factory()->create(['branch_id' => $otherBranch->id]);
    $central = Warehouse::factory()->central()->create();
    $world = purchaseWorld();
    $service = app(PurchaseOrderService::class);
    $line = ['variant_id' => $world['variant']->id, 'quantity' => '1', 'unit_cost' => '5'];

    $staff = createBranchStaff($ownBranch);
    $this->actingAs($staff);

    expect($service->create(purchaseData($world, [$line], ['warehouse_id' => $ownWarehouse->id]), $staff)->branch_id)->toEqual($ownBranch->id);
    expect(fn () => $service->create(purchaseData($world, [$line], ['warehouse_id' => $otherWarehouse->id]), $staff))->toThrow(BranchAccessDeniedException::class);
    expect(fn () => $service->create(purchaseData($world, [$line], ['warehouse_id' => $central->id]), $staff))->toThrow(BranchAccessDeniedException::class);

    // The refused attempts gave their numbers back.
    $this->actingAs(createHeadOfficeAdmin());

    expect($service->create(purchaseData($world, [$line], ['warehouse_id' => $otherWarehouse->id]), createHeadOfficeAdmin())->po_number)
        ->toEndWith('-2026-000001');
});

it('keeps a supplier with orders from being deleted', function (): void {
    $world = purchaseWorld();
    app(PurchaseOrderService::class)->create(
        purchaseData($world, [['variant_id' => $world['variant']->id, 'quantity' => '1', 'unit_cost' => '5']]),
        createStaffWithRole(RoleName::InventoryManager)
    );

    expect(fn () => app(App\Services\Purchasing\SupplierService::class)->delete($world['supplier']))
        ->toThrow(BusinessRuleException::class);

    expect(Supplier::query()->whereKey($world['supplier']->id)->exists())->toBeTrue();
});
