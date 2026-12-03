<?php

/**
 * The web flow-builder: HR adds, removes and reorders approval stages.
 *
 * Steps are positions — a request sitting at position N is decided by
 * whoever the LIVE chain names at N, so removing a stage pulls in-flight
 * requests forward past it instead of stranding them. Validation matches
 * the API step for step (one shared contract).
 */

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\CORE\Models\Permission;
use Modules\CORE\Models\User;
use Modules\HRM\Database\Seeders\ApprovalChainSeeder;
use Modules\HRM\Interfaces\Approval\ApprovalChainRepositoryInterface;
use Modules\HRM\Models\Leave\LeaveRequest;
use Modules\HRM\Services\ApprovalEngine;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(ApprovalChainSeeder::class);

    $mkUser = function (string $email, ?string $role = null): User {
        $user = User::create([
            'name' => $email,
            'email' => $email,
            'password' => Hash::make('secret123'),
            'email_verified_at' => now(),
        ]);

        if ($role !== null) {
            $user->assignRole($role);
        }

        return $user;
    };
    $mkEmployee = function (string $code, ?int $userId = null): void {
        DB::table('employees')->insert([
            'employee_id' => $code,
            'user_id' => $userId,
            'first_name' => $code,
            'status' => 'Active',
            'joining_date' => '2024-06-01',
            'is_active' => true,
            'allow_overtime' => 1,
        ]);
    };

    $this->boss = $mkUser('cb-boss@example.com');
    $mkEmployee('CB-B1', $this->boss->id);
    $this->member = $mkUser('cb-member@example.com');
    $mkEmployee('CB-M1', $this->member->id);
    DB::table('employee_supervisors')->insert([
        'employee_id' => 'CB-M1',
        'supervisor_id' => $this->boss->id,
        'supervisor_type' => 'Supervisor',
        'is_active' => true,
        'is_primary' => true,
    ]);
    $this->hr = $mkUser('cb-hr@example.com', 'HR Admin');

    $this->manager = $mkUser('cb-manager@example.com');
    Permission::firstOrCreate(['name' => ApprovalChainSeeder::PERM_MANAGE, 'guard_name' => 'web']);
    $this->manager->givePermissionTo(ApprovalChainSeeder::PERM_MANAGE);

    $this->viewer = $mkUser('cb-viewer@example.com');
    Permission::firstOrCreate(['name' => ApprovalChainSeeder::PERM_VIEW, 'guard_name' => 'web']);
    $this->viewer->givePermissionTo(ApprovalChainSeeder::PERM_VIEW);

    $this->stranger = $mkUser('cb-stranger@example.com');

    Permission::firstOrCreate(['name' => 'hrm.leaves.manage', 'guard_name' => 'web']);
    $this->member->givePermissionTo('hrm.leaves.manage');

    $this->leaveTypeId = DB::table('leave_types')->insertGetId([
        'name' => 'Annual', 'code' => 'AN', 'days_per_year' => 14,
        'is_paid' => true, 'is_active' => true,
    ]);
});

/** A valid step; overrides replace fields. */
function cbStep(object $t, array $over = []): array
{
    $chains = app(ApprovalChainRepositoryInterface::class);

    return array_merge([
        'stage_key' => $chains->stageKeys()[0],
        'stage_label' => 'Stage',
        'resolver' => 'supervisor',
        'role_name' => null,
    ], $over);
}

/** The member files a two-day leave through the web form. */
function cbApplyLeave(object $t): LeaveRequest
{
    $from = now()->addDays(7)->toDateString();
    $t->actingAs($t->member)->post('/hrm/leaves', [
        'employee_id' => 'CB-M1',
        'leave_type_id' => $t->leaveTypeId,
        'from_date' => $from,
        'to_date' => now()->addDays(8)->toDateString(),
        'reason' => 'Family trip',
    ])->assertRedirect()->assertSessionHasNoErrors();

    return LeaveRequest::query()->where('employee_id', 'CB-M1')->whereDate('from_date', $from)->firstOrFail();
}

test('the builder opens for viewers and refuses strangers', function (): void {
    $this->actingAs($this->viewer)->get('/hrm/approval-chains')->assertOk();
    $this->actingAs($this->manager)->get('/hrm/approval-chains')->assertOk();
    $this->actingAs($this->stranger)->get('/hrm/approval-chains')->assertForbidden();
});

test('stages can be reordered, added and removed', function (): void {
    // Reorder: swap the first two labels.
    $steps = array_map(
        fn (array $s, int $i): array => cbStep($this, ['stage_label' => "S{$i}", 'resolver' => 'supervisor']),
        app(ApprovalEngine::class)->steps('leave'),
        array_keys(app(ApprovalEngine::class)->steps('leave')),
    );
    [$steps[0]['stage_label'], $steps[1]['stage_label']] = [$steps[1]['stage_label'], $steps[0]['stage_label']];

    $this->actingAs($this->manager)->put('/hrm/approval-chains/leave', ['steps' => $steps])
        ->assertRedirect()->assertSessionHasNoErrors();

    $fresh = app(ApprovalEngine::class)->steps('leave');
    expect($fresh[0]['stage_label'])->toBe('S1')->and($fresh[1]['stage_label'])->toBe('S0');

    // Shrink to a single stage.
    $this->actingAs($this->manager)->put('/hrm/approval-chains/leave', [
        'steps' => [cbStep($this, ['stage_label' => 'Only'])],
    ])->assertSessionHasNoErrors();
    expect(app(ApprovalEngine::class)->steps('leave'))->toHaveCount(1);

    // Grow back to three.
    $this->actingAs($this->manager)->put('/hrm/approval-chains/leave', [
        'steps' => [
            cbStep($this, ['stage_label' => 'One']),
            cbStep($this, ['stage_label' => 'Two', 'resolver' => 'role', 'role_name' => 'HR Admin']),
            cbStep($this, ['stage_label' => 'Three', 'resolver' => 'role', 'role_name' => 'CEO']),
        ],
    ])->assertSessionHasNoErrors();
    expect(app(ApprovalEngine::class)->steps('leave'))->toHaveCount(3);
});

test('the steps contract is enforced like the api', function (): void {
    $put = fn (array $steps) => $this->actingAs($this->manager)->put('/hrm/approval-chains/leave', ['steps' => $steps]);

    $put([])->assertSessionHasErrors('steps'); // min:1
    $put(array_fill(0, 11, cbStep($this)))->assertSessionHasErrors('steps'); // max:10
    $put([cbStep($this, ['resolver' => 'role', 'role_name' => null])])->assertSessionHasErrors('steps');
    $put([cbStep($this, ['resolver' => 'supervisor', 'role_name' => 'CEO'])])->assertSessionHasErrors('steps');
    $put([cbStep($this, ['resolver' => 'role', 'role_name' => 'No Such Role'])])->assertSessionHasErrors('steps.0.role_name');
    $put([cbStep($this, ['stage_key' => 'nope'])])->assertSessionHasErrors('steps.0.stage_key');

    // Nothing above may have touched the chain.
    expect(app(ApprovalEngine::class)->steps('leave'))->toHaveCount(5);
});

test('updating is refused without the manage permission and for unknown chains', function (): void {
    $this->actingAs($this->viewer)
        ->put('/hrm/approval-chains/leave', ['steps' => [cbStep($this)]])->assertForbidden();
    $this->actingAs($this->manager)
        ->put('/hrm/approval-chains/nope', ['steps' => [cbStep($this)]])->assertNotFound();
});

test('desks follow the edited chain immediately', function (): void {
    // Leave now needs HR — and only HR.
    $this->actingAs($this->manager)->put('/hrm/approval-chains/leave', [
        'steps' => [cbStep($this, ['stage_label' => 'HR and Admin', 'resolver' => 'role', 'role_name' => 'HR Admin'])],
    ])->assertSessionHasNoErrors();

    $leave = cbApplyLeave($this);
    $snapshot = json_decode(DB::table('leave_request_workflows')->where('leave_request_id', $leave->id)->value('steps'), true);
    expect($snapshot)->toBe(['HR and Admin']);

    // The supervisor's desk is empty; HR sees the application at once.
    $this->actingAs($this->boss)->get('/hrm/leaves/approvals')->assertOk()->assertDontSee('CB-M1');
    $this->actingAs($this->hr)->get('/hrm/leaves/approvals')->assertOk()->assertSee('CB-M1');

    // And HR's single click finalizes — the walk really is one stage now.
    $this->actingAs($this->hr)->post("/hrm/leaves/{$leave->id}/approve")->assertSessionHasNoErrors();
    expect($leave->fresh()->status)->toBe('Approved');
});

test('removing a stage pulls in-flight requests forward past it', function (): void {
    $leave = cbApplyLeave($this); // filed under the 5-stage chain, sitting at stage 0

    $this->actingAs($this->manager)->put('/hrm/approval-chains/leave', [
        'steps' => [cbStep($this, ['stage_label' => 'HR and Admin', 'resolver' => 'role', 'role_name' => 'HR Admin'])],
    ])->assertSessionHasNoErrors();

    // Labels stay frozen on the snapshot; the decider follows the live chain.
    $snapshot = json_decode(DB::table('leave_request_workflows')->where('leave_request_id', $leave->id)->value('steps'), true);
    expect($snapshot)->toHaveCount(5);
    $stage = app(ApprovalEngine::class)->leaveStage($leave->fresh());
    expect($stage['approver_ids'])->toContain($this->hr->id);

    // HR sees it on their desk; the supervisor no longer does.
    $this->actingAs($this->hr)->get('/hrm/leaves/approvals')->assertOk()->assertSee('CB-M1');
    $this->actingAs($this->boss)->get('/hrm/leaves/approvals')->assertOk()->assertDontSee('CB-M1');
});
