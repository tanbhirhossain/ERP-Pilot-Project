<?php

/**
 * D-UAT-05 — every PO confirmation endpoint must honor the active approval matrix.
 * Test-only documents are fixtures; live approval-gated UAT remains paused until the role/policy
 * pair and the selected business date are stable.
 */

use Modules\CORE\Models\ApprovalPolicy;
use Modules\CORE\Models\ApprovalRequest;
use Modules\CORE\Models\User;
use Modules\CORE\Services\ApprovalService;
use Modules\PARTNER\Models\Partner;
use Modules\INVENTORY\Models\Warehouse;
use Modules\PURCHASE\Models\PurchaseOrder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

function d05PoUser(array $permissions, string $label): User
{
    $suffix = bin2hex(random_bytes(5));
    $role = Role::create(['name' => "D05 {$label} {$suffix}", 'guard_name' => 'web']);
    foreach ($permissions as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        $role->givePermissionTo($permission);
    }

    $user = User::create([
        'name' => "D-UAT-05 {$label}",
        'email' => "d05-{$label}-{$suffix}@example.test",
        'password' => bcrypt('test-only-password'),
        'email_verified_at' => now(),
    ]);
    $user->assignRole($role);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    return $user;
}

function d05PoPolicy(): ApprovalPolicy
{
    Permission::firstOrCreate(['name' => 'accounts.journals.post', 'guard_name' => 'web']);

    return ApprovalPolicy::create([
        'name' => 'D-UAT-05 distinct PO Tier 2',
        'document_type' => 'purchase_order',
        'min_amount' => 50000,
        'approver_permission' => 'accounts.journals.post',
        'require_segregation' => true,
        'priority' => 10,
        'is_active' => true,
    ]);
}

function d05DraftPo(float $amount, int $creatorId): PurchaseOrder
{
    $suffix = strtoupper(substr(bin2hex(random_bytes(5)), 0, 8));
    $vendor = Partner::create([
        'partner_code' => 'D05V'.$suffix,
        'type' => 'vendor',
        'name' => 'D-UAT-05 vendor '.$suffix,
    ]);
    $warehouse = Warehouse::create([
        'name' => 'D-UAT-05 warehouse '.$suffix,
        'code' => 'D05W'.$suffix,
        'type' => 'main',
        'is_active' => true,
        'allow_negative_stock' => false,
    ]);

    return PurchaseOrder::create([
        'order_no' => 'D05-PO-'.$suffix,
        'vendor_id' => $vendor->id,
        'warehouse_id' => $warehouse->id,
        'order_date' => '2026-11-13',
        'subtotal' => $amount,
        'discount_amount' => 0,
        'vat_amount' => 0,
        'total_amount' => $amount,
        'received_amount' => 0,
        'status' => 'draft',
        'created_by' => $creatorId,
    ]);
}

test('manager approve endpoint cannot bypass an active PO matrix', function () {
    d05PoPolicy();
    $checker = d05PoUser(['purchase.orders.approve'], 'checker');
    $order = d05DraftPo(50000, $checker->id);

    $this->actingAs($checker)
        ->post(route('purchase.orders.approve', $order))
        ->assertRedirect()
        ->assertSessionHas('error');

    $request = ApprovalRequest::where('document_type', 'purchase_order')
        ->where('document_id', $order->id)
        ->where('status', 'pending')
        ->first();

    expect($order->fresh()->status)->toBe('draft')
        ->and($order->fresh()->confirmed_at)->toBeNull()
        ->and($request)->not->toBeNull()
        ->and($request->requested_by)->toBe($checker->id)
        ->and((float) $request->amount)->toBe(50000.0);
});

test('confirm endpoint still invokes the PO matrix and leaves the draft pending approval', function () {
    config(['purchase.workflow.approval_threshold' => 50000]);
    d05PoPolicy();
    $confirmer = d05PoUser(['purchase.orders.confirm'], 'confirmer');
    $order = d05DraftPo(50000, $confirmer->id);

    $this->actingAs($confirmer)
        ->post(route('purchase.orders.confirm', $order))
        ->assertRedirect()
        ->assertSessionHas('error');

    $request = ApprovalRequest::where('document_type', 'purchase_order')
        ->where('document_id', $order->id)
        ->where('status', 'pending')
        ->first();

    expect($order->fresh()->status)->toBe('draft')
        ->and($request)->not->toBeNull()
        ->and($request->requested_by)->toBe($confirmer->id)
        ->and((float) $request->amount)->toBe(50000.0);
});

test('a PO can be confirmed only after a distinct policy approver decides the request', function () {
    config(['purchase.workflow.approval_threshold' => 50000]);
    d05PoPolicy();
    $checker = d05PoUser(['purchase.orders.confirm', 'purchase.orders.approve'], 'checker-after-approval');
    $financeApprover = d05PoUser(['accounts.journals.post'], 'finance-approver');
    $order = d05DraftPo(50000, $checker->id);

    $this->actingAs($checker)
        ->post(route('purchase.orders.confirm', $order))
        ->assertRedirect()
        ->assertSessionHas('error');

    $request = ApprovalRequest::where('document_type', 'purchase_order')
        ->where('document_id', $order->id)
        ->where('status', 'pending')
        ->firstOrFail();
    app(ApprovalService::class)->approve($request, $financeApprover, 'Distinct Tier 2 approval.');

    $this->actingAs($checker)
        ->post(route('purchase.orders.approve', $order))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($order->fresh()->status)->toBe('confirmed')
        ->and($order->fresh()->confirmed_by)->toBe($checker->id)
        ->and($request->fresh()->status)->toBe('approved')
        ->and($request->fresh()->decided_by)->toBe($financeApprover->id);
});

test('legacy manager approval remains available when no PO matrix policy applies', function () {
    $checker = d05PoUser(['purchase.orders.approve'], 'no-policy');
    $order = d05DraftPo(1000, $checker->id);

    $this->actingAs($checker)
        ->post(route('purchase.orders.approve', $order))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($order->fresh()->status)->toBe('confirmed')
        ->and(ApprovalRequest::where('document_type', 'purchase_order')->where('document_id', $order->id)->count())->toBe(0);
});
