<?php

/**
 * D-UAT-01 — the approval-policy UI and endpoint must support every document
 * type for which a service calls ApprovalService::assertAllowed(). In
 * particular, purchase requisitions were gated in code but could not be
 * configured through the policy screen.
 */

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\CORE\Models\ApprovalPolicy;
use Modules\CORE\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function uatPolicyAdmin(): User
{
    static $sequence = 0;
    $sequence++;

    Permission::firstOrCreate(['name' => 'approvals.manage', 'guard_name' => 'web']);
    $role = Role::create(['name' => "UAT Policy Admin {$sequence}", 'guard_name' => 'web']);
    $role->givePermissionTo('approvals.manage');

    $user = User::forceCreate([
        'name' => "UAT Policy Admin {$sequence}",
        'email' => "uat-policy-admin-{$sequence}@example.test",
        'password' => bcrypt('secret-password'),
        'email_verified_at' => now(),
    ]);
    $user->assignRole($role);

    return $user;
}

test('the approval-policy screen exposes purchase requisitions as a document type', function () {
    $this->actingAs(uatPolicyAdmin())
        ->get(route('core.approvals.policies'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('CORE::Approvals/Policies')
            ->has('documentTypes', 4)
            ->where('documentTypes.3.value', 'purchase_requisition')
            ->where('documentTypes.3.label', 'Purchase Requisition (submit/approve)'));
});

test('a purchase-requisition approval policy can be created through the endpoint', function () {
    $this->actingAs(uatPolicyAdmin())
        ->post(route('core.approvals.policies.store'), [
            'name' => 'High-value purchase requisitions',
            'document_type' => 'purchase_requisition',
            'min_amount' => 50000,
            'approver_permission' => 'purchase.requisitions.approve',
            'require_segregation' => true,
            'priority' => 10,
            'description' => 'UAT maker-checker policy',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $policy = ApprovalPolicy::where('document_type', 'purchase_requisition')->first();
    expect($policy)->not->toBeNull()
        ->and($policy->name)->toBe('High-value purchase requisitions')
        ->and((float) $policy->min_amount)->toBe(50000.0)
        ->and($policy->require_segregation)->toBeTrue()
        ->and($policy->is_active)->toBeTrue();
});

test('an unsupported approval-policy document type is still rejected', function () {
    $this->actingAs(uatPolicyAdmin())
        ->post(route('core.approvals.policies.store'), [
            'name' => 'Unsupported UAT type',
            'document_type' => 'vendor_payment',
            'min_amount' => 0,
            'approver_permission' => 'accounts.payments.approve',
            'require_segregation' => true,
            'priority' => 10,
        ])
        ->assertSessionHasErrors('document_type');

    expect(ApprovalPolicy::count())->toBe(0);
});
