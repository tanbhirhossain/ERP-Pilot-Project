<?php

/**
 * A purchase return has to leave the shelf at the cost the shelf holds.
 *
 * Found on the clean-install walk-through: a unit received at 1,250 had since been revalued to
 * 1,300 by a landed cost. Returning it to the vendor posted Dr AP 1,250 / Cr Inventory 1,250 while
 * the stock card relieved 1,300, and the OUT move recorded unit_cost 0 — so the movement ledger,
 * the stock valuation and the GL each reported a different number for the same unit.
 *
 * Helpers are prefixed `prc`; Pest loads every Feature file into one process.
 */

use Modules\ACCOUNTS\Models\Account;
use Modules\ACCOUNTS\Models\FiscalYear;
use Modules\ACCOUNTS\Models\Journal;
use Modules\CORE\Database\Seeders\SuperAdminSeeder;
use Modules\CORE\Models\User;
use Modules\INVENTORY\Models\Product;
use Modules\INVENTORY\Models\Stock;
use Modules\INVENTORY\Models\StockMove;
use Modules\INVENTORY\Models\Warehouse;
use Modules\PARTNER\Models\Partner;
use Modules\PURCHASE\Services\GoodsReceiptService;
use Modules\PURCHASE\Services\PurchaseOrderService;
use Modules\PURCHASE\Services\PurchaseReturnService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    $this->seed(SuperAdminSeeder::class);

    foreach (config('purchase.permissions', []) as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    FiscalYear::create([
        'name' => 'FY PR', 'code' => 'FY-PR-1',
        'start_date' => now()->startOfYear()->toDateString(),
        'end_date' => now()->endOfYear()->toDateString(),
        'status' => 'open',
    ]);

    foreach ([
        ['1200', 'Inventory', 'asset', 'debit'],
        ['2100', 'Accounts Payable', 'liability', 'credit'],
        ['2115', 'Goods Received Not Invoiced', 'liability', 'credit'],
        ['5001', 'Cost of Goods Sold', 'expense', 'debit'],
    ] as [$code, $name, $type, $nature]) {
        Account::firstOrCreate(['code' => $code], [
            'name' => $name, 'account_type' => $type, 'nature' => $nature,
            'level' => 1, 'is_group' => false, 'is_posting' => true, 'is_active' => true,
            'currency' => 'BDT', 'opening_balance' => 0,
        ]);
    }
});

it('relieves the shelf cost and keeps the GL in step with the stock card', function () {
    actingAs(User::first());

    $warehouse = Warehouse::create([
        'name' => 'PRC Store', 'code' => 'PRC-W1', 'type' => 'main',
        'is_active' => true, 'allow_negative_stock' => false,
    ]);
    $product = Product::create([
        'name' => 'PRC Sheet', 'sku' => 'PRC-1', 'type' => 'stockable',
        'status' => 'active', 'is_active' => true, 'valuation_method' => 'weighted',
        'cost_price' => 1250, 'selling_price' => 1850, 'vat_rate' => 0,
    ]);
    $vendor = Partner::create(['partner_code' => 'PRC-V1', 'type' => 'vendor', 'name' => 'PRC Supplier']);

    $order = app(PurchaseOrderService::class)->create([
        'vendor_id' => $vendor->id, 'warehouse_id' => $warehouse->id,
        'order_date' => now()->toDateString(),
        'items' => [[
            'product_id' => $product->id, 'product_name' => $product->name, 'sku' => $product->sku,
            'qty' => 4, 'unit_price' => 1250,
        ]],
    ]);
    $order = app(PurchaseOrderService::class)->confirm($order->fresh());

    $line = $order->items->first();
    $receipt = app(GoodsReceiptService::class)->create([
        'order_id' => $order->id, 'vendor_id' => $vendor->id, 'warehouse_id' => $warehouse->id,
        'receipt_date' => now()->toDateString(),
        'items' => [[
            'order_item_id' => $line->id, 'product_id' => $product->id,
            'product_name' => $product->name, 'sku' => $product->sku,
            'qty' => 4, 'unit_price' => 1250, 'discount_pct' => 0, 'vat_rate' => 0,
        ]],
    ]);
    $receipt = app(GoodsReceiptService::class)->post($receipt->fresh());

    // The shelf has since been revalued: freight capitalised, 1,300 a unit.
    $stock = Stock::where('product_id', $product->id)->where('warehouse_id', $warehouse->id)->firstOrFail();
    $stock->update(['avg_cost' => 1300, 'total_value' => 5200]);

    $return = app(PurchaseReturnService::class)->create([
        'receipt_id' => $receipt->id,
        'order_id' => $order->id,
        'vendor_id' => $vendor->id,
        'warehouse_id' => $warehouse->id,
        'return_date' => now()->toDateString(),
        'notes' => 'one damaged set',
        'items' => [[
            'product_id' => $product->id, 'product_name' => $product->name, 'sku' => $product->sku,
            'qty' => 1, 'unit_price' => 1250, 'discount_pct' => 0, 'vat_rate' => 0,
        ]],
    ]);
    $return = app(PurchaseReturnService::class)->post($return->fresh());

    // The movement tells the truth about what left the shelf.
    $move = StockMove::where('reference_no', $return->return_no)->where('direction', 'out')->firstOrFail();
    expect(round((float) $move->unit_cost, 2))->toBe(1300.0, 'the OUT move recorded a cost the shelf never carried');
    expect(round((float) $move->total_cost, 2))->toBe(1300.0);

    // Stock card: 3 left at 1,300.
    $stock->refresh();
    expect((float) $stock->qty_on_hand)->toBe(3.0);
    expect(round((float) $stock->total_value, 2))->toBe(3900.0);

    // Journal: AP Dr 1,250 (the bill), Inventory Cr 1,300 (what the shelf gave up), COGS Dr 50.
    $journal = Journal::where('reference_no', $return->return_no)->firstOrFail();
    $lines = $journal->lines()->with('account')->get();
    expect(round((float) $lines->where('account.code', '2100')->sum('debit'), 2))->toBe(1250.0);
    expect(round((float) $lines->where('account.code', '1200')->sum('credit'), 2))->toBe(1300.0);
    expect(round((float) $lines->where('account.code', '5001')->sum('debit'), 2))->toBe(50.0);
    expect(round((float) $lines->sum('debit') - (float) $lines->sum('credit'), 2))->toBe(0.0, 'the return journal does not balance');
});
