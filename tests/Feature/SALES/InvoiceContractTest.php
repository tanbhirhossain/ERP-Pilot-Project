<?php

/**
 * The sales invoice create/edit contract.
 *
 * The mirror image of PURCHASE/VendorBillContractTest: `sales_invoice_items.discount_pct` and
 * `vat_rate` are NOT NULL, `StoreInvoiceRequest` declares both `nullable`, and
 * `InvoiceService::enrichTotals()` forwards the raw row. Written before the fix and run against
 * the unchanged code so the failures are evidence.
 *
 * Helper names are prefixed: Pest loads every Feature file into one process.
 */

use Modules\CORE\Database\Seeders\SuperAdminSeeder;
use Modules\CORE\Models\User;
use Modules\INVENTORY\Models\Product;
use Modules\INVENTORY\Models\Warehouse;
use Modules\PARTNER\Models\Partner;
use Modules\SALES\Models\Invoice;

function invoiceAdmin(): User
{
    test()->seed(SuperAdminSeeder::class);

    $admin = User::where('email', config('core.super_admin.email', 'admin@example.com'))->first();
    expect($admin)->not->toBeNull('SuperAdminSeeder produced no admin user');

    return $admin;
}

function invoiceFixtures(): array
{
    $customer = Partner::create(['partner_code' => 'CUS-INV-1', 'type' => 'customer', 'name' => 'Apex Retail']);
    $warehouse = Warehouse::create(['name' => 'Main Warehouse', 'code' => 'WH-INV-1']);
    $product = Product::create([
        'name' => 'Widget',
        'sku' => 'WID-INV-1',
        'type' => 'stockable',
        'status' => 'active',
        'valuation_method' => 'weighted',
        'cost_price' => 100.00,
        'selling_price' => 150.00,
    ]);

    return [$customer, $warehouse, $product];
}

function invoicePayload(Partner $customer, Warehouse $warehouse, Product $product, array $itemOverrides = []): array
{
    return [
        'customer_id' => $customer->id,
        'warehouse_id' => $warehouse->id,
        'invoice_date' => '2026-02-01',
        'due_date' => '2026-02-15',
        'payment_method' => 'credit',
        'notes' => 'February sale',
        'items' => [
            array_merge([
                'product_id' => $product->id,
                'qty' => 3,
                'unit_price' => 200.00,
                'discount_pct' => 0,
                'vat_rate' => 0,
            ], $itemOverrides),
        ],
    ];
}

beforeEach(function () {
    $this->actingAs(invoiceAdmin());
});

test('an invoice can be created from a single line', function () {
    [$customer, $warehouse, $product] = invoiceFixtures();

    $response = $this->post(route('sales.invoices.store'), invoicePayload($customer, $warehouse, $product));

    $response->assertSessionHasNoErrors();
    $response->assertSessionHas('success');

    $invoice = Invoice::first();

    expect($invoice)->not->toBeNull('the invoice was not created')
        ->and((float) $invoice->total_amount)->toBe(600.00)
        ->and($invoice->items)->toHaveCount(1);
});

test('clearing the discount and VAT fields on an invoice line does not 500', function () {
    [$customer, $warehouse, $product] = invoiceFixtures();

    $response = $this->post(route('sales.invoices.store'), invoicePayload($customer, $warehouse, $product, [
        'discount_pct' => null,
        'vat_rate' => null,
    ]));

    $response->assertSessionHasNoErrors();
    $response->assertSessionHas('success');

    $line = Invoice::first()->items->first();

    expect((float) $line->discount_pct)->toBe(0.0, 'a cleared discount was not coerced')
        ->and((float) $line->vat_rate)->toBe(0.0, 'a cleared VAT rate was not coerced')
        ->and((float) $line->line_total)->toBe(600.00);
});

test('invoice totals apply the discount before VAT', function () {
    [$customer, $warehouse, $product] = invoiceFixtures();

    $this->post(route('sales.invoices.store'), invoicePayload($customer, $warehouse, $product, [
        'qty' => 2,
        'unit_price' => 100.00,
        'discount_pct' => 10,
        'vat_rate' => 5,
    ]))->assertSessionHasNoErrors();

    $invoice = Invoice::first();

    expect((float) $invoice->subtotal)->toBe(200.0)
        ->and((float) $invoice->discount_amount)->toBe(20.0)
        ->and((float) $invoice->vat_amount)->toBe(9.0)
        ->and((float) $invoice->total_amount)->toBe(189.0);
});

test('a posted invoice cannot be edited', function () {
    [$customer, $warehouse, $product] = invoiceFixtures();

    $invoice = Invoice::create([
        'invoice_no' => 'INV-TEST-1',
        'customer_id' => $customer->id,
        'warehouse_id' => $warehouse->id,
        'invoice_date' => '2026-02-01',
        'subtotal' => 600.00,
        'total_amount' => 600.00,
        'status' => 'posted',
        'payment_status' => 'unpaid',
    ]);

    $response = $this->put(route('sales.invoices.update', $invoice->id), invoicePayload($customer, $warehouse, $product, [
        'qty' => 99,
    ]));

    $response->assertSessionHas('error');

    expect((float) $invoice->fresh()->total_amount)->toBe(600.00, 'a posted invoice accepted an edit')
        ->and($invoice->fresh()->status)->toBe('posted');
});

/**
 * The Record-payment panel on an invoice offered Bank and bKash beside Cash but had no field to pick
 * the bank/wallet account, while InvoiceService::recordPayment refuses any non-cash method without
 * one ("Choose an active bank or wallet linked to a ledger account for non-cash payment").
 * Non-cash collections were therefore unreachable from the sales invoice screen.
 *
 * These pin the two halves: a bank payment is refused without a bank and posts against it when
 * chosen, and the Show page hands the form the active bank list the way the vendor bill screen does.
 */
test('a bank payment needs a bank account and then posts against it', function () {
    [$customer, $warehouse, $product] = invoiceFixtures();

    $mk = fn (string $code, string $name, string $type = 'asset', string $nature = 'debit') => \Modules\ACCOUNTS\Models\Account::firstOrCreate(
        ['code' => $code],
        ['name' => $name, 'account_type' => $type, 'nature' => $nature,
         'level' => 1, 'is_group' => false, 'is_posting' => true, 'is_active' => true,
         'currency' => 'BDT', 'opening_balance' => 0],
    );
    $mk('1100', 'Accounts Receivable');
    $mk('1200', 'Inventory');
    $mk('4001', 'Sales Revenue', 'income', 'credit');
    $mk('5001', 'Cost of Goods Sold', 'expense', 'debit');
    $bankAccount = $mk('100299', 'Bank Test Account');

    \Modules\ACCOUNTS\Models\FiscalYear::create([
        'name' => 'FY 2026-27', 'code' => 'FY2627-INVPAY',
        'start_date' => now()->startOfYear()->toDateString(),
        'end_date' => now()->endOfYear()->toDateString(),
        'status' => 'open',
    ]);
    $bank = \Modules\ACCOUNTS\Models\Bank::create([
        'name' => 'Test Bank', 'bank_name' => 'Test Bank Ltd', 'code' => 'BNK-INV-1',
        'account_no' => '000111222', 'account_id' => $bankAccount->id, 'is_active' => true,
    ]);

    // A service line: posting needs no stock for this test's purpose (the collection is what is
    // under test), and the invoice still journals to AR and revenue.
    $svcProduct = Product::create([
        'name' => 'Invoice pay service', 'sku' => 'SVC-INVPAY-1', 'type' => 'service',
        'status' => 'active', 'is_active' => true, 'valuation_method' => 'weighted',
        'cost_price' => 0, 'selling_price' => 200.00, 'vat_rate' => 0,
    ]);

    // A posted invoice, so the receivable subledger exists for the collection to settle.
    $svc = app(\Modules\SALES\Services\InvoiceService::class);
    $invoice = $svc->create([
        'customer_id' => $customer->id, 'warehouse_id' => $warehouse->id,
        'invoice_date' => now()->toDateString(),
        'items' => [[
            'product_id' => $svcProduct->id, 'product_name' => $svcProduct->name, 'sku' => $svcProduct->sku,
            'qty' => 2, 'unit_price' => 200.00, 'discount_pct' => 0, 'vat_rate' => 0,
        ]],
    ]);
    $svc->post($invoice->fresh());

    $response = $this->post(route('sales.invoices.pay', $invoice->id), [
        'amount' => 100, 'payment_date' => now()->toDateString(), 'method' => 'bank',
    ]);
    $response->assertSessionHas('error');
    expect(\Modules\SALES\Models\Payment::where('invoice_id', $invoice->id)->count())->toBe(0);

    $response = $this->post(route('sales.invoices.pay', $invoice->id), [
        'amount' => 100, 'payment_date' => now()->toDateString(), 'method' => 'bank', 'bank_id' => $bank->id,
    ]);
    $response->assertSessionHasNoErrors();
    $response->assertSessionHas('success');

    $payment = \Modules\SALES\Models\Payment::where('invoice_id', $invoice->id)->first();
    expect($payment)->not->toBeNull()
        ->and($payment->method)->toBe('bank')
        ->and((int) $payment->bank_id)->toBe($bank->id)
        ->and((float) $payment->amount)->toBe(100.0)
        ->and($payment->journal_id)->not->toBeNull('the collection posted no journal');
});

test('the invoice show page passes the active bank list to the payment form', function () {
    $source = file_get_contents((new ReflectionClass(\Modules\SALES\Http\Controllers\InvoiceController::class))->getFileName());

    expect($source)->toContain("'paymentAccounts'");
    expect($source)->toContain('Bank::active()');
});
