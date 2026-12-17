<?php

use Inertia\Testing\AssertableInertia as Assert;
use Modules\CORE\Models\Permission;
use Modules\CORE\Models\Role;
use Modules\CORE\Models\User;
use Modules\HRM\Database\Seeders\ApprovalChainSeeder;
use Modules\HRM\Models\Approval\ApprovalChain;
use Modules\HRM\Models\Approval\ApprovalChainStep;

function uatApprovalChainCreator(): User
{
    static $sequence = 0;
    $sequence++;

    $permission = Permission::firstOrCreate([
        'name' => ApprovalChainSeeder::PERM_MANAGE,
        'guard_name' => 'web',
    ]);
    $role = Role::create([
        'name' => 'UAT Chain Manager '.$sequence,
        'guard_name' => 'web',
    ]);
    $role->givePermissionTo($permission);

    $user = User::forceCreate([
        'name' => 'UAT Chain Manager '.$sequence,
        'email' => 'uat-chain-manager-'.$sequence.'@example.test',
        'password' => bcrypt('secret-password'),
        'email_verified_at' => now(),
    ]);
    $user->assignRole($role);

    return $user;
}

function uatApprovalChainPayload(string $key = 'leave'): array
{
    $name = $key === 'leave' ? 'Leave' : 'Overtime / Extra Duty';

    return [
        'key' => $key,
        'name' => $name,
        'steps' => [
            [
                'stage_key' => 'supervisor',
                'stage_label' => 'Supervisor',
                'resolver' => 'supervisor',
                'role_name' => null,
            ],
            [
                'stage_key' => 'hr',
                'stage_label' => 'HR and Admin',
                'resolver' => 'role',
                'role_name' => 'HR Admin',
            ],
        ],
    ];
}

test('the approval-chain builder offers only missing supported HR workflows', function () {
    $manager = uatApprovalChainCreator();

    $this->actingAs($manager)
        ->get(route('hrm.approval-chains.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('HRM::ApprovalChains/Index')
            ->has('availableChains', 2)
            ->where('availableChains.0.key', 'leave')
            ->where('availableChains.1.key', 'overtime'));

    $role = Role::create(['name' => 'HR Admin', 'guard_name' => 'web']);
    ApprovalChain::create(['key' => 'leave', 'name' => 'Existing leave', 'is_active' => true]);

    $this->actingAs($manager)
        ->get(route('hrm.approval-chains.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('availableChains', 1)
            ->where('availableChains.0.key', 'overtime'));
});

test('a chain manager can create a supported approval chain and ordered steps through the web endpoint', function () {
    $manager = uatApprovalChainCreator();
    Role::create(['name' => 'HR Admin', 'guard_name' => 'web']);

    $this->actingAs($manager)
        ->post(route('hrm.approval-chains.store'), uatApprovalChainPayload())
        ->assertRedirect(route('hrm.approval-chains.index'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    $chain = ApprovalChain::query()->where('key', 'leave')->firstOrFail();
    expect($chain->name)->toBe('Leave')
        ->and($chain->is_active)->toBeTrue();

    $steps = ApprovalChainStep::query()->where('approval_chain_id', $chain->id)->orderBy('position')->get();
    expect($steps)->toHaveCount(2)
        ->and($steps->pluck('position')->all())->toBe([0, 1])
        ->and($steps->pluck('stage_label')->all())->toBe(['Supervisor', 'HR and Admin'])
        ->and($steps->pluck('resolver')->all())->toBe(['supervisor', 'role'])
        ->and($steps[1]->role_name)->toBe('HR Admin');
});

test('chain creation rejects unsupported keys and invalid steps without writing rows', function () {
    $manager = uatApprovalChainCreator();
    Role::create(['name' => 'HR Admin', 'guard_name' => 'web']);

    $unsupported = uatApprovalChainPayload('payroll');
    $this->actingAs($manager)
        ->post(route('hrm.approval-chains.store'), $unsupported)
        ->assertRedirect()
        ->assertSessionHasErrors('key');

    $invalid = uatApprovalChainPayload();
    $invalid['steps'][1]['role_name'] = 'Unknown role';
    $this->actingAs($manager)
        ->post(route('hrm.approval-chains.store'), $invalid)
        ->assertRedirect()
        ->assertSessionHasErrors('steps.1.role_name');

    expect(ApprovalChain::query()->count())->toBe(0)
        ->and(ApprovalChainStep::query()->count())->toBe(0);
});

test('chain creation remains protected by the distinct manage permission', function () {
    $outsider = User::forceCreate([
        'name' => 'UAT Chain Outsider',
        'email' => 'uat-chain-outsider@example.test',
        'password' => bcrypt('secret-password'),
        'email_verified_at' => now(),
    ]);

    $this->actingAs($outsider)
        ->post(route('hrm.approval-chains.store'), uatApprovalChainPayload())
        ->assertForbidden();

    expect(ApprovalChain::query()->count())->toBe(0);
});
