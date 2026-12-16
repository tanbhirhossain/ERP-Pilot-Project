<?php

/**
 * A base unit of measure must be creatable from the form as the form presents it.
 *
 * The UOM create page labels the conversion factor "Base UOM (leave empty for a base unit)" and
 * its conversion input carries no required marker, and UomController validates the field
 * `nullable|numeric|min:0.0001`. Laravel's ConvertEmptyStringsToNull middleware then turns the
 * blank form field into an explicit `null`, UomRepository::create() passed the array straight to
 * Uom::create() — an INSERT that names `conversion_factor` with NULL wins over the column's
 * `default(1)` and SQLite refuses it: `NOT NULL constraint failed: inventory_uoms.conversion_factor`.
 * The very first UOM anyone creates returns a 500.
 *
 * Helpers are prefixed `uomc`; Pest loads every Feature file into one process.
 */

use Modules\CORE\Database\Seeders\SuperAdminSeeder;
use Modules\CORE\Models\User;
use Modules\INVENTORY\Models\Uom;

function uomcAdmin(): User
{
    test()->seed(SuperAdminSeeder::class);

    $admin = User::where('email', config('core.super_admin.email', 'admin@example.com'))->first();
    expect($admin)->not->toBeNull('SuperAdminSeeder produced no admin user');

    test()->actingAs($admin);

    return $admin;
}

function uomcPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Piece',
        'symbol' => 'pcs',
        'code' => 'PCS',
        'base_uom_id' => null,
        'conversion_factor' => null,
        'is_active' => true,
    ], $overrides);
}

test('a base UOM with a blank conversion factor saves instead of 500ing', function () {
    uomcAdmin();

    $this->post(route('inventory.uoms.store'), uomcPayload())
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $uom = Uom::where('code', 'PCS')->firstOrFail();

    expect((float) $uom->conversion_factor)->toBe(1.0);
});

test('a typed conversion factor is stored as given', function () {
    uomcAdmin();

    $this->post(route('inventory.uoms.store'), uomcPayload([
        'name' => 'Dozen', 'symbol' => 'dz', 'code' => 'DOZ', 'conversion_factor' => 12,
    ]))->assertRedirect()->assertSessionHasNoErrors();

    expect((float) Uom::where('code', 'DOZ')->firstOrFail()->conversion_factor)->toBe(12.0);
});

test('clearing the conversion factor on edit falls back to 1 instead of 500ing', function () {
    uomcAdmin();
    $dozen = Uom::create(['name' => 'Dozen', 'symbol' => 'dz', 'code' => 'DOZ', 'conversion_factor' => 12]);

    $this->put(route('inventory.uoms.update', $dozen->id), uomcPayload([
        'name' => 'Dozen', 'symbol' => 'dz', 'code' => 'DOZ', 'conversion_factor' => null,
    ]))->assertRedirect()->assertSessionHasNoErrors();

    expect((float) $dozen->fresh()->conversion_factor)->toBe(1.0);
});
