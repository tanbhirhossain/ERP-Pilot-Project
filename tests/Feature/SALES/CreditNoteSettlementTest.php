<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\ACCOUNTS\Models\Account;
use Modules\ACCOUNTS\Models\FiscalYear;
use Modules\CORE\Database\Seeders\SuperAdminSeeder;
use Modules\CORE\Models\User;
use Modules\INVENTORY\Models\Product;
use Modules\INVENTORY\Models\Warehouse;
use Modules\PARTNER\Models\Partner;
use Modules\SALES\Models\Invoice;
use Modules\SALES\Services\InvoiceService;

uses(RefreshDatabase::class);

/**
 * An invoice credited down to zero by a sales return must be able to reach `paid`.
 *
 * recordPayment() decided the status from paid_amount >= total_amount alone. A credit note
 * settles part of the invoice without touching paid_amount (cash truth), so an invoice whose
 * remainder was then collected stayed Partially paid forever: the header showed a balance the
 * subledger said was zero, and the over-payment guard takes min(invoice due, subledger due),
 * which is 0 - so no payment could ever arrive to clear it.
 */
beforeEach(function () {
    $this->seed(SuperAdminSeeder::class);
    $this->actingAs(User::first());

    $mk = fn (string $code, string $name, string $type = 'asset', string $nature = 'debit') => Account::firstOrCreate(
        ['code' => $code],
        ['name' => $name, 'account_type' => $type, 'nature' => $nature,
            'level' => 1, 'is_group' => false, 'is_posting' => true, 'is_active' => true,
            'currency' => 'BDT', 'opening_balance' => 0],
    );
    $mk('1001', 'Cash in Hand');
    $mk('1100', 'Accounts Receivable');
    $mk('1200', 'Inventory');
    $mk('4001', 'Sales Revenue', 'income', 'credit');
    $mk('5001', 'Cost of Goods Sold', 'expense', 'debit');

    FiscalYear::create([
        'name' => 'FY CN', 'code' => 'FY-CN-1',
        'start_date' => now()->startOfYear()->toDateString(),
        'end_date' => now()->endOfYear()->toDateString(),
        'status' => 'open',
    ]);
});

it('marks an invoice paid when a credit note plus cash settle it', function () {
    $customer = Partner::create(['partner_code' => 'CUS-CN-1', 'type' => 'customer', 'name' => 'Credit Note Customer']);
    $warehouse = Warehouse::create(['name' => 'Main Warehouse', 'code' => 'WH-CN-1']);
    $product = Product::create([
        'name' => 'CN service', 'sku' => 'SVC-CN-1', 'type' => 'service',
        'status' => 'active', 'is_active' => true, 'valuation_method' => 'weighted',
        'cost_price' => 0, 'selling_price' => 200.00, 'vat_rate' => 0,
    ]);

    $svc = app(InvoiceService::class);
    $invoice = $svc->create([
        'customer_id' => $customer->id, 'warehouse_id' => $warehouse->id,
        'invoice_date' => now()->toDateString(),
        'items' => [[
            'product_id' => $product->id, 'product_name' => $product->name, 'sku' => $product->sku,
            'qty' => 5, 'unit_price' => 200.00, 'discount_pct' => 0, 'vat_rate' => 0,
        ]],
    ]);
    $svc->post($invoice->fresh());
    $invoice->refresh();
    expect((float) $invoice->total_amount)->toBe(1000.0);

    // A credit note for 400 has settled part of the receivable (what SalesReturnService does).
    DB::table('acc_receivables')->where('journal_id', $invoice->journal_id)
        ->update(['received_amount' => 400, 'status' => 'partial']);

    $svc->recordPayment($invoice, [
        'amount' => 600, 'method' => 'cash',
        'payment_date' => now()->toDateString(),
    ]);

    $invoice->refresh();
    expect($invoice->status)->toBe('paid', 'a credit-noted invoice never reached paid');
    expect($invoice->payment_status)->toBe('paid');
    expect((float) $invoice->paid_amount)->toBe(600.0);
});

it('marks the invoice paid when the credit note alone covers it', function () {
    $customer = Partner::create(['partner_code' => 'CUS-CN-2', 'type' => 'customer', 'name' => 'Full Credit Customer']);
    $warehouse = Warehouse::create(['name' => 'Main Warehouse', 'code' => 'WH-CN-2']);
    $product = Product::create([
        'name' => 'CN service 2', 'sku' => 'SVC-CN-2', 'type' => 'service',
        'status' => 'active', 'is_active' => true, 'valuation_method' => 'weighted',
        'cost_price' => 0, 'selling_price' => 500.00, 'vat_rate' => 0,
    ]);

    $svc = app(InvoiceService::class);
    $invoice = $svc->create([
        'customer_id' => $customer->id, 'warehouse_id' => $warehouse->id,
        'invoice_date' => now()->toDateString(),
        'items' => [[
            'product_id' => $product->id, 'product_name' => $product->name, 'sku' => $product->sku,
            'qty' => 2, 'unit_price' => 500.00, 'discount_pct' => 0, 'vat_rate' => 0,
        ]],
    ]);
    $svc->post($invoice->fresh());
    $invoice->refresh();

    // The return credit note settles the receivable completely - no cash involved at all.
    DB::table('acc_receivables')->where('journal_id', $invoice->journal_id)
        ->update(['received_amount' => 1000, 'status' => 'paid']);
    $svc->syncSettlementStatus($invoice);

    $invoice->refresh();
    expect($invoice->status)->toBe('paid', 'a fully credited invoice stayed Posted');
    expect($invoice->payment_status)->toBe('paid');
});
