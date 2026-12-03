<?php

/**
 * The supervisors' own desks: stage membership authorizes.
 *
 * Each desk sees its own stage only — on web, exactly like the API always
 * allowed. A mapped supervisor WITHOUT any desk permission (the Monica
 * pattern) still opens a team-scoped desk and decides exactly the rows
 * waiting on them. The applicant can open their own record (their bell
 * deep-links there). A stage that resolves to nobody (an unmapped applicant,
 * a role nobody holds) stays visible to the desk holders instead of
 * deadlocking. Only the wildcard holder keeps the company-wide view, and
 * everyone with no desk business at all still gets 403.
 */

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\CORE\Models\Permission;
use Modules\CORE\Models\User;
use Modules\HRM\Database\Seeders\ApprovalChainSeeder;
use Modules\HRM\Models\Leave\LeaveRequest;
use Modules\HRM\Services\RosterOvertimeService;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(ApprovalChainSeeder::class);

    $mkUser = function (string $email): User {
        return User::create([
            'name' => $email,
            'email' => $email,
            'password' => Hash::make('secret123'),
            'email_verified_at' => now(),
        ]);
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

    // The supervisor: a login, a staff row, zero permissions — like Monica.
    $this->boss = $mkUser('sd-boss@example.com');
    $mkEmployee('SD-B1', $this->boss->id);

    // Their team member, mapped to them.
    $this->member = $mkUser('sd-member@example.com');
    $mkEmployee('SD-M1', $this->member->id);
    DB::table('employee_supervisors')->insert([
        'employee_id' => 'SD-M1',
        'supervisor_id' => $this->boss->id,
        'supervisor_employee_id' => 'SD-B1',
        'supervisor_type' => 'Supervisor',
        'is_active' => true,
        'is_primary' => true,
    ]);

    // Another team nobody supervises: must stay invisible to the boss.
    $this->outsider = $mkUser('sd-outsider@example.com');
    $mkEmployee('SD-X1', $this->outsider->id);

    // A stranger with no staff row and no permissions at all.
    $this->stranger = $mkUser('sd-stranger@example.com');

    // The classic desk operator, permission in hand.
    $this->desk = $mkUser('sd-desk@example.com');
    foreach (['hrm.overtimes.view', 'hrm.overtimes.approve', 'hrm.leaves.view', 'hrm.leaves.approve'] as $perm) {
        Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        $this->desk->givePermissionTo($perm);
    }

    // The member files leave through the web form (filing needs manage).
    Permission::firstOrCreate(['name' => 'hrm.leaves.manage', 'guard_name' => 'web']);
    $this->member->givePermissionTo('hrm.leaves.manage');

    $this->wed = now()->subWeek()->startOfWeek()->addDays(2)->toDateString();
    $this->leaveTypeId = DB::table('leave_types')->insertGetId([
        'name' => 'Annual', 'code' => 'AN', 'days_per_year' => 14,
        'is_paid' => true, 'is_active' => true,
    ]);
});

/** One attendance day with overtime, as the pipeline would have written it. */
function sdDaily(string $employeeId, string $date, float $ot = 2.5, float $grand = 10.5): void
{
    DB::table('attendance_dailies')->insert([
        'employee_id' => $employeeId,
        'duty_date' => $date,
        'primary_worked_hours' => $grand - $ot,
        'total_overtime_hours' => $ot,
        'grand_total_hours' => $grand,
        'status' => 'Present',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/** The member files a two-day leave through the web form. */
function sdApplyLeave(object $t, string $employeeId = 'SD-M1'): LeaveRequest
{
    $from = now()->addDays(7)->toDateString();
    $t->actingAs($t->member)->post('/hrm/leaves', [
        'employee_id' => $employeeId,
        'leave_type_id' => $t->leaveTypeId,
        'from_date' => $from,
        'to_date' => now()->addDays(8)->toDateString(),
        'reason' => 'Family trip',
    ])->assertRedirect()->assertSessionHasNoErrors();

    return LeaveRequest::query()->where('employee_id', $employeeId)->whereDate('from_date', $from)->firstOrFail();
}

test('a supervisor opens a team-scoped overtime desk, nobody elses rows', function (): void {
    sdDaily('SD-M1', $this->wed);
    sdDaily('SD-X1', $this->wed);
    app(RosterOvertimeService::class)->syncFromAttendance('Overtime', $this->wed, $this->wed);

    // No permissions — but the team queue opens, with exactly the team's row.
    $this->actingAs($this->boss)->get('/hrm/overtimes')
        ->assertOk()->assertSee('SD-M1')->assertDontSee('SD-X1');

    // A stranger with nothing waiting on them is still refused.
    $this->actingAs($this->stranger)->get('/hrm/overtimes')->assertForbidden();

    // The desk permission opens the desk — but even the desk sees only its
    // own share: the unmapped outsider (fallback), never the supervisor's row.
    $this->actingAs($this->desk)->get('/hrm/overtimes')
        ->assertOk()->assertSee('SD-X1')->assertDontSee('SD-M1');
});

test('a supervisor decides their teams overtime and is refused the rest', function (): void {
    sdDaily('SD-M1', $this->wed);
    sdDaily('SD-X1', $this->wed);
    app(RosterOvertimeService::class)->syncFromAttendance('Overtime', $this->wed, $this->wed);

    $mine = DB::table('roster_overtimes')->where('employee_id', 'SD-M1')->firstOrFail();
    $theirs = DB::table('roster_overtimes')->where('employee_id', 'SD-X1')->firstOrFail();

    // Detail pages follow the same rule: mine opens, theirs 403s.
    $this->actingAs($this->boss)->get("/hrm/overtimes/{$mine->id}")->assertOk();
    $this->actingAs($this->boss)->get("/hrm/overtimes/{$theirs->id}")->assertForbidden();

    // The applicant themself can open their own record (bell deep-link).
    $this->actingAs($this->member)->get("/hrm/overtimes/{$mine->id}")->assertOk();

    // Decide mine: the stage is recorded and the walk moves on.
    $this->actingAs($this->boss)->post("/hrm/overtimes/{$mine->id}/approve", ['hours' => 2.5])
        ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');
    expect(DB::table('overtime_request_workflows')->where('overtime_id', $mine->id)->value('current_stage'))->toBe(1);

    // Theirs is not mine to touch.
    $this->actingAs($this->boss)->post("/hrm/overtimes/{$theirs->id}/approve", ['hours' => 2.5])->assertForbidden();
    // Untouched: not even a workflow row exists for it yet.
    expect(DB::table('overtime_request_workflows')->where('overtime_id', $theirs->id)->count())->toBe(0);
});

test('a supervisor opens a team-scoped leave desk and walks the first stage', function (): void {
    $leave = sdApplyLeave($this);

    // Team-scoped approvals desk: opens, shows the one application.
    $this->actingAs($this->boss)->get('/hrm/leaves/approvals')
        ->assertOk()->assertSee('SD-M1');

    // Nobody waiting on the stranger: refused.
    $this->actingAs($this->stranger)->get('/hrm/leaves/approvals')->assertForbidden();

    // First stage from the supervisor's own desk.
    $this->actingAs($this->boss)->post("/hrm/leaves/{$leave->id}/approve", ['comments' => 'Team OK'])
        ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');
    expect($leave->fresh()->status)->toBe('Pending');
    expect((int) DB::table('leave_request_workflows')->where('leave_request_id', $leave->id)->value('current_stage'))->toBe(1);

    // The applicant reads their own application (bell deep-link), permission-free.
    $this->actingAs($this->member)->get("/hrm/leaves/{$leave->id}")->assertOk();

    // After the walk moved on, the supervisor's desk is simply empty —
    // never somebody else's rows.
    $this->actingAs($this->boss)->get('/hrm/leaves/approvals')->assertOk()->assertDontSee('SD-M1');
});

test('each overtime desk sees its own stage as the walk moves on', function (): void {
    $hr = User::create(['name' => 'sd-hr@example.com', 'email' => 'sd-hr@example.com', 'password' => Hash::make('secret123'), 'email_verified_at' => now()]);
    $hr->assignRole('HR Admin');
    $dgm = User::create(['name' => 'sd-dgm@example.com', 'email' => 'sd-dgm@example.com', 'password' => Hash::make('secret123'), 'email_verified_at' => now()]);
    $dgm->assignRole('DGM HR Admin');

    sdDaily('SD-M1', $this->wed);
    app(RosterOvertimeService::class)->syncFromAttendance('Overtime', $this->wed, $this->wed);
    $row = DB::table('roster_overtimes')->where('employee_id', 'SD-M1')->firstOrFail();

    // Stage 0: the supervisor's eyes only.
    $this->actingAs($this->boss)->get('/hrm/overtimes')->assertOk()->assertSee('SD-M1');
    $this->actingAs($hr)->get('/hrm/overtimes')->assertOk()->assertDontSee('SD-M1');
    $this->actingAs($dgm)->get('/hrm/overtimes')->assertOk()->assertDontSee('SD-M1');

    // The supervisor approves: the row moves to HR's desk and leaves the supervisor's.
    $this->actingAs($this->boss)->post("/hrm/overtimes/{$row->id}/approve", ['hours' => 2.5])->assertSessionHasNoErrors();
    $this->actingAs($hr)->get('/hrm/overtimes')->assertOk()->assertSee('SD-M1');
    $this->actingAs($this->boss)->get('/hrm/overtimes')->assertOk()->assertDontSee('SD-M1');

    // HR approves: the row moves to the DGM's desk.
    $this->actingAs($hr)->post("/hrm/overtimes/{$row->id}/approve", ['hours' => 2.5])->assertSessionHasNoErrors();
    $this->actingAs($dgm)->get('/hrm/overtimes')->assertOk()->assertSee('SD-M1');
    $this->actingAs($hr)->get('/hrm/overtimes')->assertOk()->assertDontSee('SD-M1');
});

test('the wildcard holder keeps the company-wide view', function (): void {
    Permission::firstOrCreate(['name' => '*', 'guard_name' => 'web']);
    $this->desk->givePermissionTo('*');

    sdDaily('SD-M1', $this->wed);
    sdDaily('SD-X1', $this->wed);
    app(RosterOvertimeService::class)->syncFromAttendance('Overtime', $this->wed, $this->wed);

    $this->actingAs($this->desk)->get('/hrm/overtimes')
        ->assertOk()->assertSee('SD-M1')->assertSee('SD-X1');
});

test('an ended reporting line resolves to nobody — the desk inherits the row', function (): void {
    sdDaily('SD-M1', $this->wed);
    app(RosterOvertimeService::class)->syncFromAttendance('Overtime', $this->wed, $this->wed);
    DB::table('employee_supervisors')->where('employee_id', 'SD-M1')->update(['is_active' => false]);

    // The ex-supervisor has no desk business left.
    $this->actingAs($this->boss)->get('/hrm/overtimes')->assertForbidden();

    // The fallback keeps the row moving: the desk holders see it.
    $this->actingAs($this->desk)->get('/hrm/overtimes')->assertOk()->assertSee('SD-M1');
});

test('an unmapped leave stays on the desks queue, never the supervisors', function (): void {
    sdApplyLeave($this, 'SD-M1');
    sdApplyLeave($this, 'SD-X1');

    $this->actingAs($this->boss)->get('/hrm/leaves/approvals')
        ->assertOk()->assertSee('SD-M1')->assertDontSee('SD-X1');
    $this->actingAs($this->desk)->get('/hrm/leaves/approvals')
        ->assertOk()->assertSee('SD-X1')->assertDontSee('SD-M1');
});
