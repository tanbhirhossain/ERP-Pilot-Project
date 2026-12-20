<?php

/**
 * Overtime / Extra-Duty approval flow: attendance source to approver decision.
 *
 * Pins the enterprise contract the UI and the mobile API both rely on:
 * a 30min+ attendance day materializes into a Pending request (eligible staff),
 * the sync never pings approvers (a backfill can create thousands of rows),
 * and every payload carries the machine-recorded source next to the claim so
 * nobody approves blind.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\CORE\Models\User;
use Modules\HRM\Database\Seeders\ApprovalChainSeeder;
use Modules\HRM\Models\Attendance\AttendanceDaily;
use Modules\HRM\Models\Attendance\AttendancePair;
use Modules\HRM\Models\Roster\RosterOvertime;
use Modules\HRM\Repositories\Attendance\AttendanceDailyRepository;
use Modules\HRM\Services\ApprovalEngine;
use Modules\HRM\Services\RosterOvertimeService;

beforeEach(function (): void {
    $this->seed(ApprovalChainSeeder::class);

    $this->wed = now()->subWeek()->startOfWeek()->addDays(2)->toDateString(); // last Wednesday
    $this->thu = now()->subWeek()->startOfWeek()->addDays(3)->toDateString(); // last Thursday
});

function oafUser(string $email, ?string $role = null): User
{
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
}

function oafEmployee(string $code, ?int $userId = null, array $overrides = []): void
{
    DB::table('employees')->insert(array_merge([
        'employee_id' => $code,
        'user_id' => $userId,
        'first_name' => $code,
        'status' => 'Active',
        'joining_date' => '2024-06-01',
        'is_active' => true,
        'allow_overtime' => true,
    ], $overrides));
}

function oafDaily(string $code, string $date, float $ot, float $grand = 10.0, string $status = 'Present'): void
{
    AttendanceDaily::factory()->create([
        'employee_id' => $code,
        'duty_date' => $date,
        'total_overtime_hours' => $ot,
        'grand_total_hours' => $grand,
        'status' => $status,
    ]);
}

function oafSupervisedPair(object $t): array
{
    $report = oafUser('oaf-report@example.com');
    oafEmployee('OAF-A1', $report->id);

    $sup = oafUser('oaf-sup@example.com', 'Supervisor');
    oafEmployee('OAF-S1', $sup->id);
    DB::table('employee_supervisors')->insert([
        'employee_id' => 'OAF-A1',
        'supervisor_id' => $sup->id,
        'supervisor_type' => 'Supervisor',
    ]);

    return [$report, $sup];
}

test('sync materializes a 30min-plus attendance day into a pending overtime request', function (): void {
    oafEmployee('OAF-A1');
    oafDaily('OAF-A1', $this->wed, 2.5, 10.5);

    $result = app(RosterOvertimeService::class)->syncFromAttendance('Overtime', $this->wed, $this->wed);

    expect($result['created'])->toBe(1);
    $row = RosterOvertime::where('employee_id', 'OAF-A1')->firstOrFail();
    expect($row->overtime_type)->toBe('Overtime')
        ->and((float) $row->hours)->toBe(2.5)
        ->and($row->status)->toBe('Pending');
});

test('exactly thirty minutes stays out of the queue; thirty-one seconds more goes in', function (): void {
    oafEmployee('OAF-A1');
    oafDaily('OAF-A1', $this->wed, 0.5, 8.5);
    oafDaily('OAF-A1', $this->thu, 0.51, 8.51);

    $result = app(RosterOvertimeService::class)->syncFromAttendance('Overtime', $this->wed, $this->thu);

    expect($result['created'])->toBe(1);
    expect(RosterOvertime::where('employee_id', 'OAF-A1')->count())->toBe(1);
    expect(RosterOvertime::where('employee_id', 'OAF-A1')->firstOrFail()->overtime_date->toDateString())->toBe($this->thu);
});

test('an explicitly blocked employee stays out of the overtime queue', function (): void {
    oafEmployee('OAF-A1', null, ['allow_overtime' => false]);
    oafDaily('OAF-A1', $this->wed, 3.0, 11.0);

    $result = app(RosterOvertimeService::class)->syncFromAttendance('Overtime', $this->wed, $this->wed);

    expect($result['created'])->toBe(0);
    expect(RosterOvertime::where('employee_id', 'OAF-A1')->count())->toBe(0);
});

test('sync is idempotent and never pings approvers', function (): void {
    oafEmployee('OAF-A1');
    oafDaily('OAF-A1', $this->wed, 2.0, 10.0);

    $svc = app(RosterOvertimeService::class);
    $first = $svc->syncFromAttendance('Overtime', $this->wed, $this->wed);
    $second = $svc->syncFromAttendance('Overtime', $this->wed, $this->wed);

    expect($first['created'])->toBe(1)->and($second['created'])->toBe(0);
    expect(RosterOvertime::where('employee_id', 'OAF-A1')->count())->toBe(1);
    expect(DB::table('notifications')->count())->toBe(0);
});

test('an extra-duty day syncs with whole-day hours', function (): void {
    oafEmployee('OAF-A1');
    oafDaily('OAF-A1', $this->wed, 0.0, 7.5, 'Extra Duty');

    $result = app(RosterOvertimeService::class)->syncFromAttendance('Extra Duty', $this->wed, $this->wed);

    expect($result['created'])->toBe(1);
    $row = RosterOvertime::where('employee_id', 'OAF-A1')->firstOrFail();
    expect($row->overtime_type)->toBe('Extra Duty')->and((float) $row->hours)->toBe(7.5);
});

test('self-service records carry their attendance source', function (): void {
    [$report] = oafSupervisedPair($this);
    oafDaily('OAF-A1', $this->wed, 2.25, 10.25);
    app(RosterOvertimeService::class)->syncFromAttendance('Overtime', $this->wed, $this->wed);

    $res = $this->actingAs($report, 'sanctum')->getJson('/api/v1/overtimes');

    $res->assertOk();
    $item = $res->json('data.0');
    expect((float) $item['hours'])->toBe(2.25)
        ->and((float) $item['source_hours'])->toBe(2.25)
        ->and((float) $item['worked_hours'])->toBe(10.25)
        ->and($item['attendance_status'])->toBe('Present');
});

test('the approver desk shows the pending item with its source', function (): void {
    [, $sup] = oafSupervisedPair($this);
    oafDaily('OAF-A1', $this->wed, 2.0, 10.0);

    $res = $this->actingAs($sup, 'sanctum')->getJson('/api/v1/approvals/pending?type=overtime');

    $res->assertOk();
    $items = $res->json('data.overtimes');
    expect($items)->toHaveCount(1);
    expect($items[0]['applicant']['employee_id'])->toBe('OAF-A1')
        ->and((float) $items[0]['source_hours'])->toBe(2.0)
        ->and((float) $items[0]['worked_hours'])->toBe(10.0)
        ->and($items[0]['stage_label'])->not->toBeNull();
});

test('the desk decision records a stage and the wrong desk is refused', function (): void {
    [, $sup] = oafSupervisedPair($this);
    $outsider = oafUser('oaf-outsider@example.com');
    oafDaily('OAF-A1', $this->wed, 2.0, 10.0);
    app(RosterOvertimeService::class)->syncFromAttendance('Overtime', $this->wed, $this->wed);
    $id = RosterOvertime::where('employee_id', 'OAF-A1')->firstOrFail()->id;

    $this->actingAs($outsider, 'sanctum')
        ->postJson("/api/v1/approvals/overtimes/{$id}/approve", [])
        ->assertStatus(403);

    $this->actingAs($sup, 'sanctum')
        ->postJson("/api/v1/approvals/overtimes/{$id}/approve", ['comments' => 'Verified with gate log.'])
        ->assertOk();

    expect(DB::table('overtime_approval_actions')->where('overtime_id', $id)->count())->toBe(1);
});

test('a pipeline-materialized day pings its first stage exactly once', function (): void {
    [, $sup] = oafSupervisedPair($this);

    $pair = AttendancePair::factory()->create([
        'employee_id' => 'OAF-A1',
        'duty_date' => $this->wed,
        'duty_type' => 'Primary',
        'punch_in' => $this->wed.' 09:00:00',
        'punch_out' => $this->wed.' 20:00:00',
        'worked_hours' => 11.0,
    ]);

    app(AttendanceDailyRepository::class)->upsertForPair($pair);

    expect(RosterOvertime::where('employee_id', 'OAF-A1')->count())->toBe(1);
    $pings = fn () => DB::table('notifications')->where('notifiable_id', $sup->id)->count();
    $first = $pings();
    expect($first)->toBeGreaterThan(0);

    // A recompute that only refreshes the same day stays silent.
    app(AttendanceDailyRepository::class)->upsertForPair($pair->fresh());
    expect($pings())->toBe($first);
});

test('approval pings deep-link to the record', function (): void {
    [$report, $sup] = oafSupervisedPair($this);

    $this->actingAs($report, 'sanctum')->postJson('/api/v1/overtimes', [
        'overtime_date' => $this->wed,
        'overtime_type' => 'Overtime',
        'hours' => 2,
        'reason' => 'Deep-link probe',
    ])->assertCreated();

    $id = RosterOvertime::where('employee_id', 'OAF-A1')->firstOrFail()->id;
    $note = DB::table('notifications')->where('notifiable_id', $sup->id)->orderByDesc('created_at')->first();
    $data = json_decode($note->data, true);

    expect($data['ref_type'])->toBe('overtime')
        ->and($data['ref_id'])->toBe($id)
        ->and($data['url'])->toBe("/hrm/overtimes/{$id}")
        ->and($data['level'])->toBe('info');
});

test('junk supervisor rows never poison the stage', function (): void {
    [$report, $sup] = oafSupervisedPair($this);
    // A mapping row pointing at nobody (the FK only lets NULL through, never '').
    DB::table('employee_supervisors')->insert([
        'employee_id' => 'OAF-A1', 'supervisor_id' => null, 'supervisor_type' => 'Supervisor',
    ]);

    // The valid mapping survives; the dead row vanishes instead of becoming user 0.
    expect(app(ApprovalEngine::class)->supervisorIds('OAF-A1'))->toBe([$sup->id]);

    DB::table('employee_supervisors')->where('employee_id', 'OAF-A1')->where('supervisor_id', $sup->id)->delete();
    expect(app(ApprovalEngine::class)->supervisorIds('OAF-A1'))->toBe([]);
});

test('rejecting without a reason is refused', function (): void {
    [, $sup] = oafSupervisedPair($this);
    oafDaily('OAF-A1', $this->wed, 2.0, 10.0);
    app(RosterOvertimeService::class)->syncFromAttendance('Overtime', $this->wed, $this->wed);
    $id = RosterOvertime::where('employee_id', 'OAF-A1')->firstOrFail()->id;

    $this->actingAs($sup, 'sanctum')
        ->postJson("/api/v1/approvals/overtimes/{$id}/reject", [])
        ->assertStatus(422);

    expect(RosterOvertime::find($id)->status)->toBe('Pending');
});
