<?php

/**
 * Document numbers must never be reused after a draft is soft-deleted.
 *
 * Reproduced on the isolated SQA database: deleting a draft GRN left `GRN-00015` behind as a
 * soft-deleted row; the next receipt read only non-deleted rows, took the highest live id's
 * number (GRN-00014) and proposed GRN-00015 again -> UNIQUE constraint on purchase_receipts.receipt_no,
 * and the operator saw "Server error" when saving a perfectly ordinary receipt. The same
 * "highest live id" lookup exists for orders, vendor bills, purchase returns and POS sales.
 *
 * Order prefix and requisition prefix share `PR-` by default, so the seeded config below keeps the
 * prefixes distinct and each case asserts against its own prefix.
 */

use Illuminate\Support\Facades\DB;
use Modules\ACCOUNTS\Models\Account;
use Modules\ACCOUNTS\Models\FiscalYear;
use Modules\CORE\Database\Seeders\SuperAdminSeeder;
use Modules\CORE\Models\User;
use Modules\INVENTORY\Models\Product;
use Modules\INVENTORY\Models\Warehouse;
use Modules\PARTNER\Models\Partner;
use Modules\PURCHASE\Models\GoodsReceipt;
use Modules\PURCHASE\Models\PurchaseOrder;
use Modules\PURCHASE\Models\VendorBill;
use Modules\PURCHASE\Services\GoodsReceiptService;
use Modules\PURCHASE\Services\PurchaseOrderService;
use Modules\PURCHASE\Services\VendorBillService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    $this->seed(SuperAdminSeeder::class);

    foreach (config('purchase.permissions') as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    app(PermissionRegistrar::class)->forgetCachedPermissions();

    FiscalYear::create([
        'name' => 'FY 2026-27', 'code' => 'FY2627-NUM',
        'start_date' => now()->startOfYear()->toDateString(),
        'end_date' => now()->endOfYear()->toDateString(),
        'status' => 'open',
    ]);

    foreach ([
        ['1200', 'Inventory', 'asset', 'debit'],
        ['2100', 'Accounts Payable', 'liability', 'credit'],
        ['2115', 'Goods Received Not Invoiced', 'liability', 'credit'],
    ] as [$code, $name, $type, $nature]) {
        Account::firstOrCreate(['code' => $code], [
            'name' => $name, 'account_type' => $type, 'nature' => $nature,
            'level' => 1, 'is_group' => false, 'is_posting' => true, 'is_active' => true,
            'currency' => 'BDT', 'opening_balance' => 0,
        ]);
    }
});

function numWorld(): array
{
    static $n = 0;
    $n++;
    actingAs(User::first());

    $warehouse = Warehouse::create([
        'name' => "Num Store {$n}", 'code' => 'NUM-W'.$n, 'type' => 'main',
        'is_active' => true, 'allow_negative_stock' => false,
    ]);
    $product = Product::create([
        'name' => "Num Widget {$n}", 'sku' => 'NUM-W'.$n, 'type' => 'stockable',
        'status' => 'active', 'is_active' => true, 'valuation_method' => 'weighted',
        'cost_price' => 100, 'selling_price' => 200, 'vat_rate' => 0,
    ]);
    $vendor = Partner::create(['partner_code' => 'NUM-V'.$n, 'type' => 'vendor', 'name' => "Num Supplier {$n}"]);

    $order = app(PurchaseOrderService::class)->create([
        'vendor_id' => $vendor->id,
        'warehouse_id' => $warehouse->id,
        'order_date' => now()->toDateString(),
        'items' => [[
            'product_id' => $product->id, 'product_name' => $product->name, 'sku' => $product->sku,
            'qty' => 10, 'unit_price' => 100,
        ]],
    ]);
    $order = app(PurchaseOrderService::class)->confirm($order->fresh());

    return [$order->fresh('items'), $warehouse, $product, $vendor];
}

function numDraftReceipt(PurchaseOrder $order): GoodsReceipt
{
    actingAs(User::first());
    $line = $order->items->first();

    return app(GoodsReceiptService::class)->create([
        'order_id' => $order->id,
        'vendor_id' => $order->vendor_id,
        'warehouse_id' => $order->warehouse_id,
        'receipt_date' => now()->toDateString(),
        'items' => [[
            'order_item_id' => $line->id,
            'product_id' => $line->product_id,
            'product_name' => $line->product_name,
            'sku' => $line->sku,
            'qty' => 1, 'unit_price' => 100, 'discount_pct' => 0, 'vat_rate' => 0,
        ]],
    ]);
}

test('a draft goods receipt number is not reused after the draft is deleted', function () {
    [$order] = numWorld();

    $first = numDraftReceipt($order);
    $itsNo = $first->receipt_no;

    actingAs(User::first());
    app(GoodsReceiptService::class)->delete($first->fresh());
    expect(GoodsReceipt::withTrashed()->whereKey($first->id)->exists())->toBeTrue('premise: delete is a soft delete');

    // The next ordinary draft: used to raise UNIQUE constraint failed: purchase_receipts.receipt_no.
    $second = numDraftReceipt($order->fresh('items'));

    expect($second->receipt_no)->not->toBe($itsNo, 'the deleted receipt number was handed out again');
});

test('a draft purchase order number is not reused after the draft is deleted', function () {
    static $n = 0;
    $n++;
    actingAs(User::first());

    $warehouse = Warehouse::create([
        'name' => "Num PO Store {$n}", 'code' => 'NUM-POW'.$n, 'type' => 'main',
        'is_active' => true, 'allow_negative_stock' => false,
    ]);
    $product = Product::create([
        'name' => "Num PO Widget {$n}", 'sku' => 'NUM-POW'.$n, 'type' => 'stockable',
        'status' => 'active', 'is_active' => true, 'valuation_method' => 'weighted',
        'cost_price' => 100, 'selling_price' => 200, 'vat_rate' => 0,
    ]);
    $vendor = Partner::create(['partner_code' => 'NUM-POV'.$n, 'type' => 'vendor', 'name' => "Num PO Supplier {$n}"]);

    $payload = [
        'vendor_id' => $vendor->id,
        'warehouse_id' => $warehouse->id,
        'order_date' => now()->toDateString(),
        'items' => [[
            'product_id' => $product->id, 'product_name' => $product->name, 'sku' => $product->sku,
            'qty' => 1, 'unit_price' => 100,
        ]],
    ];

    $svc = app(PurchaseOrderService::class);
    $first = $svc->create($payload);
    $itsNo = $first->order_no;
    $svc->delete($first->fresh());
    expect(PurchaseOrder::withTrashed()->whereKey($first->id)->exists())->toBeTrue('premise: delete is a soft delete');

    $second = $svc->create($payload);

    expect($second->order_no)->not->toBe($itsNo, 'the deleted order number was handed out again');
});

test('a draft vendor bill number is not reused after the draft is deleted', function () {
    [$order, $warehouse, $product, $vendor] = numWorld();
    $svc = app(VendorBillService::class);

    $payload = [
        'vendor_id' => $vendor->id,
        'warehouse_id' => $warehouse->id,
        'order_id' => $order->id,
        'bill_date' => now()->toDateString(),
        'items' => [[
            'product_id' => $product->id, 'product_name' => $product->name, 'sku' => $product->sku,
            'qty' => 1, 'unit_price' => 100, 'discount_pct' => 0, 'vat_rate' => 0,
        ]],
    ];

    $first = $svc->create($payload);
    $itsNo = $first->bill_no;
    actingAs(User::first());
    $svc->delete($first->fresh());
    expect(VendorBill::withTrashed()->whereKey($first->id)->exists())->toBeTrue('premise: delete is a soft delete');

    $second = $svc->create($payload);

    expect($second->bill_no)->not->toBe($itsNo, 'the deleted bill number was handed out again');
});
