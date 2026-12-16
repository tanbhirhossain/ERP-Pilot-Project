<?php

/**
 * SQA-OBS-INCREMENTS - the increments register had no sortable column, and "All active employees"
 * was a one-click bulk action that never said how many people it was about to create records for.
 *
 * Helpers are prefixed `incs`; Pest loads every Feature file into one process.
 */

use Modules\CORE\Models\User;
use Modules\HRM\Models\Employee\Employee;
use Modules\HRM\Models\Employee\EmployeeSalary;
use Modules\PAYROLL\Models\SalaryIncrement;
use Modules\PAYROLL\Database\Seeders\PAYROLLPermissionSeeder;
use Modules\CORE\Models\Role;

function incsActor(): User
{
    $role = Role::query()->firstOrCreate(['name' => 'Admin', 'guard_name' => 'web']);
    app(PAYROLLPermissionSeeder::class)->run();

    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

/** @return array{0: Employee, 1: SalaryIncrement} */
function incsIncrement(string $code, array $overrides = []): array
{
    $employee = Employee::factory()->create([
        'employee_id' => $code,
        'first_name' => 'Inc',
        'last_name' => $code,
        'full_name' => 'Inc '.$code,
        'status' => 'Active',
        'is_active' => true,
    ]);

    EmployeeSalary::factory()->create([
        'employee_id' => $employee->employee_id,
        'basic_salary' => 20000,
        'gross_salary' => 30000,
        'house_rent' => 6000,
        'medical_allowance' => 1500,
        'other_allowance' => 2500,
        'net_salary' => 30000,
        'effective_from' => '2020-01-01',
        'effective_to' => null,
        'is_current' => true,
    ]);

    $increment = SalaryIncrement::query()->create($overrides + [
        'employee_id' => $employee->employee_id,
        'employee_name' => $employee->full_name,
        'increment_type' => 'percentage',
        'increment_value' => 10,
        'previous_basic' => 20000,
        'new_basic' => 22000,
        'previous_gross' => 30000,
        'new_gross' => 33000,
        'effective_date' => '2026-10-01',
        'status' => 'pending',
        'reason' => 'Annual review.',
    ]);

    return [$employee, $increment];
}

test('the register sorts by a whitelisted column and ignores a column it does not know', function (): void {
    $actor = incsActor();
    // Two rows whose employee_id order is the opposite of their effective_date order, so the
    // assertions can tell a real sort from the default newest-first order.
    incsIncrement('INCS-A', ['effective_date' => '2026-12-01']);
    incsIncrement('INCS-B', ['effective_date' => '2026-01-01']);

    $response = $this->actingAs($actor)->get(route('payroll.increments.index', [
        'sort' => 'employee_id', 'dir' => 'asc',
    ]));
    $response->assertOk();

    $rows = collect($response->viewData('page')['props']['increments']['data'] ?? []);
    expect($rows)->not->toBeEmpty()
        ->and($rows->pluck('employee_id')->all())->toBe(['INCS-A', 'INCS-B']);

    // Descending on the same column reverses it.
    $desc = $this->actingAs($actor)->get(route('payroll.increments.index', [
        'sort' => 'employee_id', 'dir' => 'desc',
    ]));
    $descRows = collect($desc->viewData('page')['props']['increments']['data'] ?? []);
    expect($descRows->pluck('employee_id')->all())->toBe(['INCS-B', 'INCS-A']);

    // An invented column degrades to the default order instead of erroring the page (SQA-036).
    $bogus = $this->actingAs($actor)->get(route('payroll.increments.index', [
        'sort' => 'not_a_column; DROP TABLE salary_increments', 'dir' => 'sideways',
    ]));
    $bogus->assertOk();
    expect($bogus->viewData('page')['props']['increments']['data'] ?? [])->not->toBeEmpty();
});

test('the increment screen states how many employees the all scope would target', function (): void {
    $actor = incsActor();
    incsIncrement('INCS-C');

    $page = $this->actingAs($actor)->get(route('payroll.increments.create'));
    $page->assertOk();
    $count = $page->viewData('page')['props']['allScopeCount'] ?? null;
    expect($count)->toBeInt()->toBeGreaterThan(0);

    $json = $this->actingAs($actor)->getJson(route('payroll.increments.eligible-count', [
        'effective_date' => '2026-06-30',
    ]));
    $json->assertOk();
    expect($json->json('count'))->toBeInt()->toBe($count);

    // A malformed date must not 500 the count - it falls back to today.
    $fallback = $this->actingAs($actor)->getJson(route('payroll.increments.eligible-count', [
        'effective_date' => 'not-a-date',
    ]));
    $fallback->assertOk();
    expect($fallback->json('count'))->toBeInt();
});

test('the register page marks its sortable columns so the table can draw the arrows', function (): void {
    $source = file_get_contents(dirname(__DIR__, 3).'/modules/PAYROLL/Resources/js/Pages/Increments/Index.vue');

    expect($source)->toContain("key:'employee_id',label:'Employee',sortable:true")
        ->and($source)->toContain("key:'effective_date',label:'Effective',sortable:true")
        ->and($source)->toContain("key:'status',label:'Status',sortable:true");
});
