<?php

/**
 * Stock adjustments and the cost of the goods they move.
 *
 * The create form's Unit Cost is optional and its placeholder promises "Auto if empty", but
 * `AdjustmentService::create()` passed the payload straight to the repository, which stored a
 * blank as `0`: multiplying qty by `unit_cost ?? 0`. An increase with no cost raises the shelf
 * quantity with no value behind it — post() skips the GL leg for a zero net value
 * (`abs($netValue) > 0.005`), so the stock subledger and GL 1200 drift apart by the shelf value
 * of the goods. TransferService already resolved this for transfers (SQA-075); this pins the
 * same contract for adjustments: a blank line snapshots the shelf cost, avg cost first and the
 * product's cost price as fallback.
 *
 * Helpers are prefixed `adjc`; Pest loads every Feature file into one process.
 */

use Modules\CORE\Database\Seeders\SuperAdminSeeder;
use Modules\CORE\Models\User;
use Modules\INVENTORY\Models\Adjustment;
use Modules\INVENTORY\Models\Product;
use Modules\INVENTORY\Models\Stock;
use Modules\INVENTORY\Models\Warehouse;
use Modules\INVENTORY\Services\AdjustmentService;

function adjcAdmin(): User
{
    test()->seed(SuperAdminSeeder::class);

    $admin = User::where('email', config('core.super_admin.email', 'admin@example.com'))->first();
    expect($admin)->not->toBeNull('SuperAdminSeeder produced no admin user');

    test()->actingAs($admin);

    return $admin;
}

function adjcWarehouse(): Warehouse
{
    return Warehouse::create([
        'name' => 'ADJC Central Warehouse',
        'code' => 'ADJC-WH-1',
        'type' => 'main',
        'is_active' => true,
        'is_default' => true,
        'allow_negative_stock' => true,
    ]);
}

function adjcProduct(string $sku = 'ADJC-PROD-1', float $costPrice = 1250.00): Product
{
    return Product::create([
        'name' => 'ADJC Cotton Fabric',
        'sku' => $sku,
        'type' => 'stockable',
        'status' => 'active',
        'valuation_method' => 'weighted',
        'cost_price' => $costPrice,
        'selling_price' => 1500.00,
    ]);
}

function adjcPayload(Warehouse $warehouse, Product $product, ?float $unitCost = null): array
{
    return [
        'warehouse_id' => $warehouse->id,
        'type' => 'increase',
        'reason' => 'Cycle count surplus',
        'items' => [
            [
                'product_id' => $product->id,
                'qty' => 2,
                'unit_cost' => $unitCost,
            ],
        ],
    ];
}

test('a blank unit cost snapshots the shelf average instead of booking zero', function () {
    adjcAdmin();
    $warehouse = adjcWarehouse();
    $product = adjcProduct();
    Stock::create([
        'product_id' => $product->id, 'warehouse_id' => $warehouse->id,
        'qty_on_hand' => 10, 'qty_reserved' => 0, 'qty_available' => 10,
        'avg_cost' => 750.00, 'total_value' => 7500.00,
    ]);

    $adjustment = app(AdjustmentService::class)->create(adjcPayload($warehouse, $product));

    expect((float) $adjustment->items[0]->unit_cost)->toBe(750.0)
        ->and((float) $adjustment->items[0]->total_cost)->toBe(1500.0);
});

test('a blank unit cost falls back to the product cost when no shelf average exists', function () {
    adjcAdmin();
    $warehouse = adjcWarehouse();
    $product = adjcProduct('ADJC-PROD-2', 1250.00);

    $adjustment = app(AdjustmentService::class)->create(adjcPayload($warehouse, $product));

    expect((float) $adjustment->items[0]->unit_cost)->toBe(1250.0)
        ->and((float) $adjustment->items[0]->total_cost)->toBe(2500.0);
});

test('a typed unit cost is left exactly as the user gave it', function () {
    adjcAdmin();
    $warehouse = adjcWarehouse();
    $product = adjcProduct('ADJC-PROD-3');
    Stock::create([
        'product_id' => $product->id, 'warehouse_id' => $warehouse->id,
        'qty_on_hand' => 10, 'qty_reserved' => 0, 'qty_available' => 10,
        'avg_cost' => 750.00, 'total_value' => 7500.00,
    ]);

    $adjustment = app(AdjustmentService::class)->create(adjcPayload($warehouse, $product, 900.00));

    expect((float) $adjustment->items[0]->unit_cost)->toBe(900.0)
        ->and((float) $adjustment->items[0]->total_cost)->toBe(1800.0);
});
