<?php

declare(strict_types=1);

use App\Models\Supplier;
use App\Models\User;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    seedRbac();
});

/**
 * A staff user holding only the given permissions.
 *
 * @param  list<string>  $permissions
 */
function supplierStaff(array $permissions): User
{
    $role = Role::firstOrCreate(['name' => 'sup-' . md5(implode(',', $permissions)), 'guard_name' => 'web']);
    $role->syncPermissions($permissions);

    $user = User::factory()->create(['has_all_branch_access' => true]);
    $user->assignRole($role->name);

    return $user;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function supplierPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Square Foods Ltd',
        'contact_person' => 'Mr. Rahim',
        'phone' => '01712345678',
        'email' => 'Sales@Square.example',
        'address' => 'Gulshan, Dhaka',
        'city' => 'Dhaka',
        'tax_id' => '1234567890',
        'payment_terms_days' => '30',
        'credit_limit' => '500000',
        'notes' => '',
        'is_active' => '1',
    ], $overrides);
}

it('creates suppliers with generated codes', function (): void {
    $admin = createHeadOfficeAdmin();

    $this->actingAs($admin)->post('/admin/suppliers', supplierPayload())->assertRedirect(route('admin.suppliers.index'));
    $this->actingAs($admin)->post('/admin/suppliers', supplierPayload(['name' => 'Second Supplier']));

    $first = Supplier::query()->where('name', 'Square Foods Ltd')->firstOrFail();

    expect($first->code)->toBe('SUP-000001');
    expect($first->email)->toBe('sales@square.example');
    expect($first->payment_terms_days)->toBe(30);
    expect($first->credit_limit)->toBe('500000.00');
    expect($first->notes)->toBeNull();
    expect(Supplier::query()->where('name', 'Second Supplier')->value('code'))->toBe('SUP-000002');
});

it('rejects invalid supplier data', function (array $overrides, string $invalidField): void {
    Supplier::factory()->create(['name' => 'Taken Name']);

    $this->actingAs(createHeadOfficeAdmin())
        ->post('/admin/suppliers', supplierPayload($overrides))
        ->assertSessionHasErrors($invalidField);

    expect(Supplier::query()->where('name', 'Square Foods Ltd')->exists())->toBeFalse();
})->with([
    'missing name' => [['name' => ''], 'name'],
    'duplicate name' => [['name' => 'Taken Name'], 'name'],
    'bad phone' => [['phone' => 'call me'], 'phone'],
    'bad email' => [['email' => 'not-an-email'], 'email'],
    'missing payment terms' => [['payment_terms_days' => ''], 'payment_terms_days'],
    'payment terms too long' => [['payment_terms_days' => '400'], 'payment_terms_days'],
    'negative credit limit' => [['credit_limit' => '-5'], 'credit_limit'],
    'three decimals in credit limit' => [['credit_limit' => '10.555'], 'credit_limit'],
]);

it('updates a supplier but never its code', function (): void {
    $supplier = Supplier::factory()->create(['code' => 'SUP-000042', 'name' => 'Old Name']);

    $this->actingAs(createHeadOfficeAdmin())
        ->put(route('admin.suppliers.update', $supplier), supplierPayload(['name' => 'New Name', 'code' => 'HACKED', 'is_active' => '0']))
        ->assertRedirect(route('admin.suppliers.index'));

    $supplier = $supplier->fresh();

    expect($supplier->code)->toBe('SUP-000042');
    expect($supplier->name)->toBe('New Name');
    expect($supplier->is_active)->toBeFalse();

    // Its own name does not count as a duplicate.
    $this->actingAs(createHeadOfficeAdmin())
        ->put(route('admin.suppliers.update', $supplier), supplierPayload(['name' => 'New Name']))
        ->assertSessionDoesntHaveErrors('name');
});

it('deletes and restores a supplier', function (): void {
    $supplier = Supplier::factory()->create();
    $admin = createHeadOfficeAdmin();

    $this->actingAs($admin)->delete(route('admin.suppliers.destroy', $supplier))->assertRedirect(route('admin.suppliers.index'));

    expect(Supplier::onlyTrashed()->whereKey($supplier->id)->exists())->toBeTrue();

    $this->actingAs($admin)->post(route('admin.suppliers.restore', $supplier))->assertRedirect(route('admin.suppliers.index'));

    expect(Supplier::query()->whereKey($supplier->id)->exists())->toBeTrue();
});

it('searches and filters suppliers', function (): void {
    $rice = Supplier::factory()->create(['name' => 'Rice Traders', 'phone' => '01811111111', 'is_active' => true]);
    $oil = Supplier::factory()->create(['name' => 'Oil House', 'phone' => '01922222222', 'is_active' => false]);
    $admin = createHeadOfficeAdmin();

    $ids = fn (string $query): array => $this->actingAs($admin)->get('/admin/suppliers' . $query)->viewData('suppliers')->pluck('id')->all();

    expect($ids('?search=Rice'))->toBe([$rice->id]);
    expect($ids('?search=01922'))->toBe([$oil->id]);
    expect($ids('?search=' . $rice->code))->toBe([$rice->id]);
    expect($ids('?active=0'))->toBe([$oil->id]);
    expect($ids('?active=1'))->toBe([$rice->id]);
});

it('follows the permissions of each kind of user', function (): void {
    $supplier = Supplier::factory()->create();

    $this->actingAs(supplierStaff(['products.view']))->get('/admin/suppliers')->assertForbidden();

    $viewer = supplierStaff(['suppliers.view']);

    $this->actingAs($viewer)->get('/admin/suppliers')->assertOk();
    $this->actingAs($viewer)->get('/admin/suppliers/create')->assertForbidden();
    $this->actingAs($viewer)->get(route('admin.suppliers.edit', $supplier))->assertForbidden();
    $this->actingAs($viewer)->delete(route('admin.suppliers.destroy', $supplier))->assertForbidden();

    $editor = supplierStaff(['suppliers.view', 'suppliers.create', 'suppliers.update']);

    $this->actingAs($editor)->get('/admin/suppliers/create')->assertOk();
    $this->actingAs($editor)->get(route('admin.suppliers.edit', $supplier))->assertOk();
    $this->actingAs($editor)->delete(route('admin.suppliers.destroy', $supplier))->assertForbidden();
});
