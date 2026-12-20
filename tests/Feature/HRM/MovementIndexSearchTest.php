<?php

/**
 * SQA-OBS-MOVEMENTS (third half) - the movements register was a StaticTable: no search box and no
 * sortable column at all, which at volume made the list unmanageable.
 *
 * Helpers are prefixed `mvx`; Pest loads every Feature file into one process.
 */

use Modules\CORE\Database\Seeders\SuperAdminSeeder;
use Modules\CORE\Models\User;
use Modules\HRM\Models\Department;
use Modules\HRM\Models\Designation;
use Modules\HRM\Models\Employee\Employee;
use Modules\HRM\Models\EmployeeMovement;

function mvxAdmin(): User
{
    test()->seed(SuperAdminSeeder::class);
    $admin = User::query()->where('email', config('core.super_admin.email', 'admin@example.com'))->firstOrFail();
    $admin->assignRole('Super Admin');

    return $admin;
}

function mvxEmployee(string $code, string $name): Employee
{
    $dept = Department::factory()->create();
    $desig = Designation::factory()->create(['department_id' => $dept->id]);

    return Employee::query()->create([
        'employee_id' => $code,
        'first_name' => $name,
        'last_name' => 'Test',
        'full_name' => $name.' Test',
        'email' => strtolower($code).'@example.test',
        'status' => 'Active',
        'is_active' => true,
        'joining_date' => '2024-01-01',
        'employment_type' => 'Permanent',
        'gender' => 'Male',
        'duty_hours' => 8,
        'department_id' => $dept->id,
        'designation_id' => $desig->id,
    ]);
}

function mvxMovement(Employee $employee, array $overrides = []): EmployeeMovement
{
    return EmployeeMovement::query()->create($overrides + [
        'movement_no' => 'MOV-T'.strtoupper(substr($employee->employee_id, -3)),
        'employee_id' => $employee->employee_id,
        'movement_type' => 'Transfer',
        'effective_date' => '2026-06-01',
        'from_department_id' => $employee->department_id,
        'to_department_id' => $employee->department_id,
        'from_designation_id' => $employee->designation_id,
        'to_designation_id' => $employee->designation_id,
        'from_salary' => 0,
        'to_salary' => 0,
        'increment_amount' => 0,
        'status' => 'Draft',
    ]);
}

test('the movements register searches by movement no, employee id and employee name', function (): void {
    $admin = mvxAdmin();
    $aysha = mvxEmployee('MVX-001', 'Aysha Rahman');
    $karim = mvxEmployee('MVX-002', 'Karim Chowdhury');
    mvxMovement($aysha, ['movement_no' => 'MOV-00041', 'status' => 'Pending']);
    mvxMovement($karim, ['movement_no' => 'MOV-00042', 'status' => 'Draft']);

    $byNo = $this->actingAs($admin)->get(route('hrm.movements.index', ['search' => 'MOV-00041']));
    $byNo->assertOk();
    $rows = collect($byNo->viewData('page')['props']['movements']['data'] ?? []);
    expect($rows)->toHaveCount(1)
        ->and($rows->first()['movement_no'])->toBe('MOV-00041');

    $byName = $this->actingAs($admin)->get(route('hrm.movements.index', ['search' => 'Chowdhury']));
    $nameRows = collect($byName->viewData('page')['props']['movements']['data'] ?? []);
    expect($nameRows)->toHaveCount(1)
        ->and($nameRows->first()['employee_id'])->toBe('MVX-002');

    $byCode = $this->actingAs($admin)->get(route('hrm.movements.index', ['search' => 'MVX-001']));
    expect(collect($byCode->viewData('page')['props']['movements']['data'] ?? []))->toHaveCount(1);
});

test('the movements register sorts on a whitelisted column and ignores an invented one', function (): void {
    $admin = mvxAdmin();
    $first = mvxEmployee('MVX-011', 'Zubair Ahmed');
    $second = mvxEmployee('MVX-012', 'Anika Das');
    // employee_id order is the opposite of the default effective_date order.
    mvxMovement($first, ['movement_no' => 'MOV-00051', 'effective_date' => '2026-12-01']);
    mvxMovement($second, ['movement_no' => 'MOV-00052', 'effective_date' => '2026-01-01']);

    $asc = $this->actingAs($admin)->get(route('hrm.movements.index', ['sort' => 'employee_id', 'dir' => 'asc']));
    $asc->assertOk();
    $ids = collect($asc->viewData('page')['props']['movements']['data'] ?? [])->pluck('employee_id')->all();
    expect($ids)->toBe(['MVX-011', 'MVX-012']);

    $desc = $this->actingAs($admin)->get(route('hrm.movements.index', ['sort' => 'employee_id', 'dir' => 'desc']));
    $descIds = collect($desc->viewData('page')['props']['movements']['data'] ?? [])->pluck('employee_id')->all();
    expect($descIds)->toBe(['MVX-012', 'MVX-011']);

    // An invented column degrades to the default order instead of erroring the page (SQA-036).
    $bogus = $this->actingAs($admin)->get(route('hrm.movements.index', ['sort' => 'not_a_column', 'dir' => 'sideways']));
    $bogus->assertOk();
    expect(collect($bogus->viewData('page')['props']['movements']['data'] ?? []))->not->toBeEmpty();
});

test('the movements register filters by status through the DataTable filter shape', function (): void {
    $admin = mvxAdmin();
    $pending = mvxEmployee('MVX-021', 'Pending Person');
    $draft = mvxEmployee('MVX-022', 'Draft Person');
    mvxMovement($pending, ['movement_no' => 'MOV-00061', 'status' => 'Pending']);
    mvxMovement($draft, ['movement_no' => 'MOV-00062', 'status' => 'Draft']);

    $response = $this->actingAs($admin)->get(route('hrm.movements.index', ['filters' => ['status' => 'Pending']]));
    $response->assertOk();
    $rows = collect($response->viewData('page')['props']['movements']['data'] ?? []);
    expect($rows)->toHaveCount(1)
        ->and($rows->first()['status'])->toBe('Pending');
});
