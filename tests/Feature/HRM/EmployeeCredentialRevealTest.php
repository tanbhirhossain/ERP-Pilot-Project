<?php

/**
 * SQA-OBS-01 - the temporary password for a newly hired employee used to be appended to the
 * success toast: unreadable by the third second, impossible to copy, and gone forever. It now
 * travels in its own pulled session key and the index shows it once in a reveal card, the same
 * shape the API-token page already uses.
 *
 * Helpers are prefixed `crd`; Pest loads every Feature file into one process.
 */

use Modules\CORE\Database\Seeders\SuperAdminSeeder;
use Modules\CORE\Models\User;
use Modules\HRM\Models\Department;
use Modules\HRM\Models\Designation;

function crdAdmin(): User
{
    test()->seed(SuperAdminSeeder::class);
    $admin = User::query()->where('email', config('core.super_admin.email', 'admin@example.com'))->firstOrFail();
    $admin->assignRole('Super Admin');

    return $admin;
}

function crdHirePayload(string $email, string $code): array
{
    $dept = Department::factory()->create();
    $desig = Designation::factory()->create(['department_id' => $dept->id]);

    return [
        'employee_id' => $code,
        'first_name' => 'Cred',
        'last_name' => $code,
        'email' => $email,
        'phone' => '01711111111',
        'department_id' => $dept->id,
        'designation_id' => $desig->id,
        'employment_type' => 'Permanent',
        'status' => 'Active',
        'joining_date' => '2026-01-01',
        'gender' => 'Male',
        'policy' => ['shift_type' => 'Fixed', 'grace_time_in' => 10, 'grace_time_out' => 10],
        'salary' => ['basic_salary' => 30000, 'other_allowance' => 15000, 'gross_salary' => 45000],
    ];
}

test('the temporary password is not in the toast, it is revealed once on the index page', function (): void {
    $admin = crdAdmin();

    $response = $this->actingAs($admin)->post(route('hrm.employees.store'), crdHirePayload('cred1@example.test', 'CRED-001'));
    $response->assertRedirect(route('hrm.employees.index'));

    // The toast announces the account and nothing more. A credential in a 5-second toast is the
    // defect this test exists for.
    $flash = (string) $response->getSession()->get('success');
    expect($flash)->toContain('CRED-001')
        ->and($flash)->toContain('sign-in was created')
        ->and($flash)->not->toContain('temporary password')
        ->and($flash)->not->toContain('password:');

    // The credential travels in its own key and the index passes it as a prop.
    $creds = $response->getSession()->get('employee_credentials');
    expect($creds)->toBeArray()
        ->and($creds['employee_id'])->toBe('CRED-001')
        ->and($creds['password'])->toBeString()->not->toBeEmpty();

    $page = $this->actingAs($admin)->get(route('hrm.employees.index'));
    $page->assertOk();
    $props = $page->viewData('page')['props'];
    expect($props['credentials'] ?? null)->toBeArray()
        ->and($props['credentials']['employee_id'])->toBe('CRED-001')
        ->and($props['credentials']['password'])->toBe($creds['password']);

    // Shown once: on the next render the key is gone.
    $again = $this->actingAs($admin)->get(route('hrm.employees.index'));
    $again->assertOk();
    expect($again->viewData('page')['props']['credentials'] ?? null)->toBeNull();
});

test('a login that was linked to an existing account never carries a credential', function (): void {
    $admin = crdAdmin();

    // An existing user already owns this address; hiring on it links rather than provisions, so no
    // temporary password exists and no reveal card may appear.
    $existing = User::factory()->create(['email' => 'cred-linked@example.test']);

    $linked = $this->actingAs($admin)->post(route('hrm.employees.store'), crdHirePayload('cred-linked@example.test', 'CRED-003'));

    expect($linked->getSession()->get('employee_credentials'))->toBeNull()
        ->and((string) $linked->getSession()->get('success'))->toContain('Linked to the existing user account')
        ->and((string) $linked->getSession()->get('success'))->not->toContain('temporary password');

    $page = $this->actingAs($admin)->get(route('hrm.employees.index'));
    expect($page->viewData('page')['props']['credentials'] ?? null)->toBeNull();
    expect($existing->id)->toBeInt();
});
