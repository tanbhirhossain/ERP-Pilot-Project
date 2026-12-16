<?php

/**
 * SQA-OBS-MOVEMENTS — approving a movement that changes nothing must not claim it changed things.
 *
 * A Promotion whose "To" fields were all left blank was drafted, submitted and approved as a
 * no-op, and the toast still said "employee master and salary history updated". The approval is
 * allowed (an empty correction is harmless); the sentence is not — HR reads the toast as the
 * record of what happened.
 *
 * Helpers are prefixed `mvt`; Pest loads every Feature file into one process.
 */

use Modules\CORE\Database\Seeders\SuperAdminSeeder;
use Modules\CORE\Models\User;
use Modules\HRM\Models\Department;
use Modules\HRM\Models\Designation;
use Modules\HRM\Models\Employee\Employee;
use Illuminate\Support\Facades\DB;

function mvtActor(string $email = 'mvt.maker@example.test'): User
{
    $user = User::query()->where('email', $email)->first();
    if ($user !== null) {
        return $user;
    }

    $user = User::create([
        'name' => 'MVT User',
        'email' => $email,
        'password' => bcrypt('secret-password'),
        'email_verified_at' => now(),
    ]);
    $user->assignRole('Super Admin');

    return $user;
}

function mvtBoot(): User
{
    test()->seed(SuperAdminSeeder::class);
    User::query()->where('email', config('core.super_admin.email', 'admin@example.com'))
        ->firstOrFail()
        ->assignRole('Super Admin');

    return mvtActor();
}

function mvtEmployee(string $code): Employee
{
    $department = Department::query()->create(['name' => 'MVT Dept '.$code, 'code' => 'MVT-D-'.$code]);
    $designation = Designation::query()->create(['name' => 'MVT Role '.$code, 'code' => 'MVT-R-'.$code]);

    $employee = Employee::query()->create([
        'employee_id' => $code,
        'first_name' => 'Mvt',
        'last_name' => $code,
        'full_name' => 'Mvt '.$code,
        'email' => strtolower($code).'@example.test',
        'gender' => 'Male',
        'joining_date' => '2026-01-01',
        'employment_type' => 'Permanent',
        'status' => 'Active',
        'is_active' => true,
        'duty_hours' => 8,
        'department_id' => $department->id,
        'designation_id' => $designation->id,
    ]);

    DB::table('employee_salaries')->insert([
        'employee_id' => $code,
        'basic_salary' => 20000, 'gross_salary' => 30000,
        'house_rent' => 9000, 'medical_allowance' => 1500, 'other_allowance' => 3500,
        'net_salary' => 30000, 'effective_from' => '2026-01-01', 'is_current' => true,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    return $employee;
}

test('a movement that changes nothing says so, instead of claiming the employee was updated', function (): void {
    $maker = mvtBoot();
    $checker = mvtActor('mvt.checker@example.test');
    mvtEmployee('MVT-001');

    $this->actingAs($maker)->post(route('hrm.movements.store'), [
        'employee_id' => 'MVT-001',
        'movement_type' => 'Promotion',
        'effective_date' => '2026-06-01',
        'reason' => 'No fields chosen on purpose: the "To" side is blank.',
    ])->assertRedirect();

    $movement = DB::table('hrm_employee_movements')->where('employee_id', 'MVT-001')->firstOrFail();

    $this->actingAs($maker)->post(route('hrm.movements.submit', $movement->id))->assertRedirect();

    $response = $this->actingAs($checker)->post(route('hrm.movements.approve', $movement->id));
    $response->assertRedirect();

    $flash = (string) $response->getSession()->get('success');
    expect($flash)->toContain('approved')
        ->and($flash)->toContain('no field was changed')
        ->and($flash)->not->toContain('salary history updated');
});

test('a movement that does change something names what it updated', function (): void {
    $maker = mvtBoot();
    $checker = mvtActor('mvt.checker@example.test');
    $employee = mvtEmployee('MVT-002');
    $newDepartment = Department::query()->where('name', 'MVT Dept MVT-001')->first()
        ?? Department::query()->create(['name' => 'MVT Dept target', 'code' => 'MVT-D-T']);

    $this->actingAs($maker)->post(route('hrm.movements.store'), [
        'employee_id' => 'MVT-002',
        'movement_type' => 'Transfer',
        'effective_date' => '2026-06-01',
        'to_department_id' => $newDepartment->id,
        'reason' => 'Transferred to another department.',
    ])->assertRedirect();

    $movement = DB::table('hrm_employee_movements')->where('employee_id', 'MVT-002')->firstOrFail();
    $this->actingAs($maker)->post(route('hrm.movements.submit', $movement->id))->assertRedirect();

    $response = $this->actingAs($checker)->post(route('hrm.movements.approve', $movement->id));
    $flash = (string) $response->getSession()->get('success');

    expect($flash)->toContain('updated: department')
        ->and($flash)->not->toContain('no field was changed');

    expect((int) Employee::query()->where('employee_id', 'MVT-002')->value('department_id'))->toBe((int) $newDepartment->id);
});
