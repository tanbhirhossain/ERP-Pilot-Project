<?php

/**
 * A landed cost can only go onto stock that is still on the shelf.
 *
 * Found on the clean-install walk-through: a 20-unit GRN at 1,250, fifteen units sold, then a
 * 1,000 freight bill allocated to the receipt. The allocation journal debited Inventory for the
 * whole 1,000 while the stock row was only raised by 250 (the 5/20 still on hand), so GL 1200
 * stood 750 away from the stock valuation with nothing left to reconcile them. The share that
 * belongs to the units already sold is a COGS true-up, not stock value.
 *
 * Helpers are prefixed `lcx`; Pest loads every Feature file into one process.
 */

use Modules\ACCOUNTS\Models\Account;
use Modules\ACCOUNTS\Models\FiscalYear;
use Modules\ACCOUNTS\Models\Journal;
use Modules\CORE\Database\Seeders\SuperAdminSeeder;
use Modules\CORE\Models\User;
use Modules\INVENTORY\Models\Product;
use Modules\INVENTORY\Models\Stock;
use Modules\INVENTORY\Models\Warehouse;
use Modules\PARTNER\Models\Partner;
use Modules\PURCHASE\Models\LandedCost;
use Modules\PURCHASE\Models\PurchaseOrder;
use Modules\PURCHASE\Services\GoodsReceiptService;
use Modules\PURCHASE\Services\LandedCostService;
use Modules\PURCHASE\Services\PurchaseOrderService;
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
        'name' => 'FY LC', 'code' => 'FY-LC-1',
        'start_date' => now()->startOfYear()->toDateString(),
        'end_date' => now()->endOfYear()->toDateString(),
        'status' => 'open',
    ]);

    foreach ([
        ['1100', 'Accounts Receivable', 'asset', 'debit'],
        ['1200', 'Inventory', 'asset', 'debit'],
        ['2100', 'Accounts Payable', 'liability', 'credit'],
        ['2115', 'Goods Received Not Invoiced', 'liability', 'credit'],
        ['4001', 'Sales Revenue', 'income', 'credit'],
        ['5001', 'Cost of Goods Sold', 'expense', 'debit'],
        ['6000', 'Landed Cost Expense', 'expense', 'debit'],
    ] as [$code, $name, $type, $nature]) {
        Account::firstOrCreate(['code' => $code], [
            'name' => $name, 'account_type' => $type, 'nature' => $nature,
            'level' => 1, 'is_group' => false, 'is_posting' => true, 'is_active' => true,
            'currency' => 'BDT', 'opening_balance' => 0,
        ]);
    }
});

it('capitalises only the units still on hand and sends the rest to COGS', function () {
    actingAs(User::first());

    $warehouse = Warehouse::create([
        'name' => 'LCX Store', 'code' => 'LCX-W1', 'type' => 'main',
        'is_active' => true, 'allow_negative_stock' => false,
    ]);
    $product = Product::create([
        'name' => 'LCX Sheet', 'sku' => 'LCX-1', 'type' => 'stockable',
        'status' => 'active', 'is_active' => true, 'valuation_method' => 'weighted',
        'cost_price' => 1250, 'selling_price' => 1850, 'vat_rate' => 0,
    ]);
    $vendor = Partner::create(['partner_code' => 'LCX-V1', 'type' => 'vendor', 'name' => 'LCX Supplier']);

    $order = app(PurchaseOrderService::class)->create([
        'vendor_id' => $vendor->id, 'warehouse_id' => $warehouse->id,
        'order_date' => now()->toDateString(),
        'items' => [[
            'product_id' => $product->id, 'product_name' => $product->name, 'sku' => $product->sku,
            'qty' => 20, 'unit_price' => 1250,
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
            'qty' => 20, 'unit_price' => 1250, 'discount_pct' => 0, 'vat_rate' => 0,
        ]],
    ]);
    $receipt = app(GoodsReceiptService::class)->post($receipt->fresh());

    // 15 of the 20 units have since been sold; 5 remain on the shelf.
    $stock = Stock::where('product_id', $product->id)->where('warehouse_id', $warehouse->id)->firstOrFail();
    $stock->update(['qty_on_hand' => 5, 'total_value' => 6250, 'avg_cost' => 1250]);

    $lc = app(LandedCostService::class)->create([
        'receipt_id' => $receipt->id,
        'allocation_basis' => 'value',
        'notes' => 'LCX freight',
        'lines' => [['name' => 'Freight', 'amount' => 1000, 'account_id' => null]],
    ]);
    $lc = app(LandedCostService::class)->allocate($lc->fresh());

    $stock->refresh();
    // Only the 5 units on hand can carry cost: 1000 * 5/20 = 250.
    expect(round((float) $stock->total_value, 2))->toBe(6500.0, 'the shelf took more landed cost than the units it holds');

    $journal = Journal::where('reference_no', $lc->lc_no)->firstOrFail();
    $lines = $journal->lines()->with('account')->get();

    $invDebit = (float) $lines->where('account.code', '1200')->sum('debit');
    $cogsDebit = (float) $lines->where('account.code', '5001')->sum('debit');
    $credit = (float) $lines->sum('credit');

    expect(round($invDebit, 2))->toBe(250.0, 'the journal debited Inventory for cost the shelf never held');
    expect(round($cogsDebit, 2))->toBe(750.0, 'the sold units share never landed in COGS');
    expect(round($credit, 2))->toBe(1000.0);
    expect(round($invDebit + $cogsDebit - $credit, 2))->toBe(0.0);

    // The ledger and the stock card must agree after allocation.
    $glInventory = (float) $lines->where('account.code', '1200')->sum('debit');
    expect(round($stock->total_value, 2))->toBe(round(6250 + $glInventory, 2));
});
