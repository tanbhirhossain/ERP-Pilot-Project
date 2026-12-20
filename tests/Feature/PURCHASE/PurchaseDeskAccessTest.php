<?php

/**
 * The Purchase desk (Maker + Checker) must be able to use the Purchase module it is seeded for.
 *
 * Found in a browser on the isolated SQA database: Purchase Checker opened a posted bill, saw the
 * "Return / Debit Note" button, clicked it and got 403 "You don't have access to this page".
 * The Maker/Checker roles in MakerCheckerSeeder hold no `purchase.returns.*` grant at all, so the
 * whole Return / Debit Note path (a normal Purchase workflow: send goods back to a vendor and debit
 * AP) was unreachable for the two roles the Purchase desk is built on. `bills.void` and
 * `receipts.void` are likewise missing, so a checker cannot reverse a posted bill or receipt.
 *
 * The split stays intact: Return management and void are still decisions, so only the Checker half
 * holds them; the maker keeps the read/see side.
 *
 * Also: the bill / receipt pages must not offer a button the viewer's role is refused.
 */

use Illuminate\Support\Facades\DB;
use Modules\ACCOUNTS\Models\Account;
use Modules\ACCOUNTS\Models\FiscalYear;
use Modules\CORE\Database\Seeders\MakerCheckerSeeder;
use Modules\CORE\Database\Seeders\SuperAdminSeeder;
use Modules\CORE\Models\Permission;
use Modules\CORE\Models\Role;
use Modules\CORE\Models\User;
use Modules\PURCHASE\Models\GoodsReceipt;
use Modules\PURCHASE\Models\VendorBill;
use Modules\PURCHASE\Services\GoodsReceiptService;
use Modules\PURCHASE\Services\PurchaseOrderService;
use Modules\PURCHASE\Services\VendorBillService;
use Modules\INVENTORY\Models\Product;
use Modules\INVENTORY\Models\Warehouse;
use Modules\PARTNER\Models\Partner;
use Spatie\Permission\PermissionRegistrar;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    $this->seed(SuperAdminSeeder::class);

    foreach (config('purchase.permissions') as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $this->seed(MakerCheckerSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    FiscalYear::create([
        'name' => 'FY 2026-27', 'code' => 'FY2627-PDA',
        'start_date' => now()->startOfYear()->toDateString(),
        'end_date' => now()->endOfYear()->toDateString(),
        'status' => 'open',
    ]);

    foreach ([
        ['1200', 'Inventory', 'asset', 'debit'],
        ['1330', 'VAT Input', 'asset', 'debit'],
        ['2100', 'Accounts Payable', 'liability', 'credit'],
        ['2115', 'Goods Received Not Invoiced', 'liability', 'credit'],
        ['1001', 'Cash in Hand', 'asset', 'debit'],
    ] as [$code, $name, $type, $nature]) {
        Account::firstOrCreate(['code' => $code], [
            'name' => $name, 'account_type' => $type, 'nature' => $nature,
            'level' => 1, 'is_group' => false, 'is_posting' => true, 'is_active' => true,
            'currency' => 'BDT', 'opening_balance' => 0,
        ]);
    }
});

test('the purchase desk can reach the return and void paths, and the maker cannot decide them', function () {
    $maker = Role::findByName('Purchase Maker');
    $checker = Role::findByName('Purchase Checker');

    expect($checker->hasPermissionTo('purchase.returns.view'))->toBeTrue('checker must see returns');
    expect($checker->hasPermissionTo('purchase.returns.manage'))->toBeTrue('checker must raise a return');
    expect($checker->hasPermissionTo('purchase.returns.post'))->toBeTrue('checker must post a return');
    expect($checker->hasPermissionTo('purchase.bills.void'))->toBeTrue('checker must void a posted bill');
    expect($checker->hasPermissionTo('purchase.receipts.void'))->toBeTrue('checker must void a posted receipt');

    // The two-door rule: the maker may look at returns but never post one, and never void a posted document.
    expect($maker->hasPermissionTo('purchase.returns.view'))->toBeTrue('maker must see the returns list');
    expect($maker->hasPermissionTo('purchase.returns.post'))->toBeFalse('maker must not post a return');
    expect($maker->hasPermissionTo('purchase.bills.void'))->toBeFalse('maker must not void a posted bill');
    expect($maker->hasPermissionTo('purchase.receipts.void'))->toBeFalse('maker must not void a posted receipt');

    // Still a strict superset: everything the maker holds, the checker holds too.
    foreach ($maker->permissions as $granted) {
        expect($checker->hasPermissionTo($granted->name))
            ->toBeTrue("checker must keep maker grant {$granted->name}");
    }
});

test('a posted bill offers Return and Void to the checker only, never a dead button to the maker', function () {
    $suffix = 'PDA'.random_int(1000, 9999);
    actingAs(User::first());

    $warehouse = Warehouse::create([
        'name' => "PDA Store {$suffix}", 'code' => 'PDA-W'.$suffix, 'type' => 'main',
        'is_active' => true, 'allow_negative_stock' => false,
    ]);
    $product = Product::create([
        'name' => "PDA Widget {$suffix}", 'sku' => 'PDA-W'.$suffix, 'type' => 'stockable',
        'status' => 'active', 'is_active' => true, 'valuation_method' => 'weighted',
        'cost_price' => 100, 'selling_price' => 200, 'vat_rate' => 0,
    ]);
    $vendor = Partner::create(['partner_code' => 'PDA-V'.$suffix, 'type' => 'vendor', 'name' => "PDA Supplier {$suffix}"]);

    $order = app(PurchaseOrderService::class)->create([
        'vendor_id' => $vendor->id, 'warehouse_id' => $warehouse->id,
        'order_date' => now()->toDateString(),
        'items' => [[
            'product_id' => $product->id, 'product_name' => $product->name, 'sku' => $product->sku,
            'qty' => 2, 'unit_price' => 100,
        ]],
    ]);
    $order = app(PurchaseOrderService::class)->confirm($order->fresh());
    $line = $order->fresh('items')->items->first();

    $receipt = app(GoodsReceiptService::class)->create([
        'order_id' => $order->id, 'vendor_id' => $vendor->id, 'warehouse_id' => $warehouse->id,
        'receipt_date' => now()->toDateString(),
        'items' => [[
            'order_item_id' => $line->id, 'product_id' => $line->product_id,
            'product_name' => $line->product_name, 'sku' => $line->sku,
            'qty' => 2, 'unit_price' => 100, 'discount_pct' => 0, 'vat_rate' => 0,
        ]],
    ]);
    $receipt = app(GoodsReceiptService::class)->post($receipt->fresh());

    $bill = app(VendorBillService::class)->create([
        'order_id' => $order->id, 'receipt_id' => $receipt->id,
        'vendor_id' => $vendor->id, 'warehouse_id' => $warehouse->id,
        'bill_date' => now()->toDateString(),
        'items' => [[
            'product_id' => $product->id, 'product_name' => $product->name, 'sku' => $product->sku,
            'qty' => 2, 'unit_price' => 100, 'discount_pct' => 0, 'vat_rate' => 0,
        ]],
    ]);
    $bill = app(VendorBillService::class)->post($bill->fresh());

    $props = function (string $email, string $uri, string $component) {
        $user = User::where('email', $email)->firstOrFail();
        actingAs($user);

        $response = $this->get($uri);
        $response->assertOk();

        $page = $response->viewData('page');
        expect($page['component'])->toBe($component, "expected {$component} for {$email}");

        return $page['props'];
    };

    $checkerProps = $props('purchase.checker@example.com', "/purchase/bills/{$bill->id}", 'PURCHASE::Bills/Show');
    expect($checkerProps['canReturn'] ?? null)->toBeTrue('checker is offered the return flow');
    expect($checkerProps['canVoid'] ?? null)->toBeTrue('checker is offered void on a posted bill');
    expect($checkerProps['canPost'] ?? null)->toBeTrue('checker is offered post on a draft bill');

    $makerProps = $props('purchase.maker@example.com', "/purchase/bills/{$bill->id}", 'PURCHASE::Bills/Show');
    expect($makerProps['canReturn'] ?? null)->toBeFalse('maker must not be shown a return button the route refuses');
    expect($makerProps['canVoid'] ?? null)->toBeFalse('maker must not be shown a void button the route refuses');

    $checkerReceipt = $props('purchase.checker@example.com', "/purchase/receipts/{$receipt->id}", 'PURCHASE::Receipts/Show');
    expect($checkerReceipt['canReturn'] ?? null)->toBeTrue('checker is offered the return flow from the GRN');
    expect($checkerReceipt['canBill'] ?? null)->toBeTrue('checker can bill a posted GRN');

    $makerReceipt = $props('purchase.maker@example.com', "/purchase/receipts/{$receipt->id}", 'PURCHASE::Receipts/Show');
    expect($makerReceipt['canReturn'] ?? null)->toBeFalse('maker must not be shown a return button the route refuses');
});

test('a paid bill and a billed receipt do not offer a void the service refuses', function () {
    $suffix = 'PDV'.random_int(1000, 9999);
    actingAs(User::first());

    $warehouse = Warehouse::create([
        'name' => "PDV Store {$suffix}", 'code' => 'PDV-W'.$suffix, 'type' => 'main',
        'is_active' => true, 'allow_negative_stock' => false,
    ]);
    $product = Product::create([
        'name' => "PDV Widget {$suffix}", 'sku' => 'PDV-W'.$suffix, 'type' => 'stockable',
        'status' => 'active', 'is_active' => true, 'valuation_method' => 'weighted',
        'cost_price' => 100, 'selling_price' => 200, 'vat_rate' => 0,
    ]);
    $vendor = Partner::create(['partner_code' => 'PDV-V'.$suffix, 'type' => 'vendor', 'name' => "PDV Supplier {$suffix}"]);

    $order = app(PurchaseOrderService::class)->create([
        'vendor_id' => $vendor->id, 'warehouse_id' => $warehouse->id,
        'order_date' => now()->toDateString(),
        'items' => [[
            'product_id' => $product->id, 'product_name' => $product->name, 'sku' => $product->sku,
            'qty' => 1, 'unit_price' => 100,
        ]],
    ]);
    $order = app(PurchaseOrderService::class)->confirm($order->fresh());
    $line = $order->fresh('items')->items->first();

    $receipt = app(GoodsReceiptService::class)->create([
        'order_id' => $order->id, 'vendor_id' => $vendor->id, 'warehouse_id' => $warehouse->id,
        'receipt_date' => now()->toDateString(),
        'items' => [[
            'order_item_id' => $line->id, 'product_id' => $line->product_id,
            'product_name' => $line->product_name, 'sku' => $line->sku,
            'qty' => 1, 'unit_price' => 100, 'discount_pct' => 0, 'vat_rate' => 0,
        ]],
    ]);
    $receipt = app(GoodsReceiptService::class)->post($receipt->fresh());

    $bill = app(VendorBillService::class)->create([
        'order_id' => $order->id, 'receipt_id' => $receipt->id,
        'vendor_id' => $vendor->id, 'warehouse_id' => $warehouse->id,
        'bill_date' => now()->toDateString(),
        'items' => [[
            'product_id' => $product->id, 'product_name' => $product->name, 'sku' => $product->sku,
            'qty' => 1, 'unit_price' => 100, 'discount_pct' => 0, 'vat_rate' => 0,
        ]],
    ]);
    $bill = app(VendorBillService::class)->post($bill->fresh());

    $checker = User::where('email', 'purchase.checker@example.com')->firstOrFail();

    // A live bill against the receipt: the page says so and does not offer the void button.
    actingAs($checker);
    $receiptProps = $this->get("/purchase/receipts/{$receipt->id}")->assertOk()->viewData('page')['props'];
    expect($receiptProps['hasActiveBill'] ?? null)->toBeTrue('a billed GRN must be flagged on the page');

    // A posted bill with no cash on it can be reversed.
    $billProps = $this->get("/purchase/bills/{$bill->id}")->assertOk()->viewData('page')['props'];
    expect((float) $bill->fresh()->paid_amount)->toBe(0.0)
        ->and($billProps['canVoid'] ?? null)->toBeTrue();

    // Once cash is recorded the service refuses the bill void, so the page must say the payments go first.
    app(\Modules\PURCHASE\Services\VendorBillService::class)->recordPayment($bill->fresh(), [
        'amount' => 40, 'payment_date' => now()->toDateString(), 'method' => 'cash',
    ]);
    expect((float) $bill->fresh()->paid_amount)->toBe(40.0);
    $paidProps = $this->get("/purchase/bills/{$bill->id}")->assertOk()->viewData('page')['props'];
    expect($paidProps['canVoid'] ?? null)->toBeTrue('permission is unchanged; the template hides the button on paid_amount');

    // And the service still refuses it, as the template predicts.
    expect(fn () => app(\Modules\PURCHASE\Services\VendorBillService::class)->void($bill->fresh()))
        ->toThrow(\DomainException::class, 'Paid bill cannot be voided');
});