<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\CORE\Models\User;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

function supUser(string $email): User
{
    return User::create([
        'name' => $email,
        'email' => $email,
        'password' => Hash::make('secret123'),
        'email_verified_at' => now(),
    ]);
}

function supEmployee(string $code, ?int $userId = null): void
{
    DB::table('employees')->insert([
        'employee_id' => $code,
        'user_id' => $userId,
        'first_name' => $code,
        'status' => 'Active',
        'joining_date' => '2024-06-01',
        'is_active' => true,
        'allow_overtime' => true,
    ]);
}

function supWorkbook(array $rows): string
{
    $sheet = (new Spreadsheet())->getActiveSheet();
    $sheet->setTitle('Mapping');
    $sheet->fromArray([
        ['employee_id', 'full_name', 'department', 'designation', 'supervisor_employee_id', 'supervisor_type', 'is_primary'],
        ...$rows,
    ]);
    $path = tempnam(sys_get_temp_dir(), 'supmap').'.xlsx';
    (new Xlsx($sheet->getParent()))->save($path);

    return $path;
}

test('the filled template imports and resolves supervisor logins', function (): void {
    $boss = supUser('sup-boss@example.com');
    $lieutenant = supUser('sup-lieu@example.com');
    supEmployee('SUP-BOSS', $boss->id);
    supEmployee('SUP-LIEU', $lieutenant->id);
    supEmployee('SUP-A1');

    $file = supWorkbook([
        ['SUP-A1', 'A One', '', '', 'SUP-LIEU', 'Supervisor', 'TRUE'],
        ['SUP-LIEU', 'Lieutenant', '', '', 'SUP-BOSS', 'Manager', 'TRUE'],
        ['SUP-BOSS', 'Big Boss', '', '', '', '', ''], // top of the chain
    ]);

    $this->artisan('hrm:import-supervisors', ['file' => $file])->assertSuccessful();

    expect(DB::table('employee_supervisors')->where('employee_id', 'SUP-A1')->first())
        ->supervisor_id->toBe($lieutenant->id)
        ->supervisor_employee_id->toBe('SUP-LIEU')
        ->and(DB::table('employee_supervisors')->where('employee_id', 'SUP-LIEU')->first()->supervisor_id)
        ->toBe($boss->id)
        ->and(DB::table('employee_supervisors')->where('employee_id', 'SUP-BOSS')->count())->toBe(0);
});

test('re-importing replaces stale mappings instead of stacking them', function (): void {
    $old = supUser('sup-old@example.com');
    $new = supUser('sup-new@example.com');
    supEmployee('SUP-OLD', $old->id);
    supEmployee('SUP-NEW', $new->id);
    supEmployee('SUP-A2');
    DB::table('employee_supervisors')->insert([
        'employee_id' => 'SUP-A2', 'supervisor_id' => $old->id, 'supervisor_type' => 'Supervisor',
    ]);

    $file = supWorkbook([['SUP-A2', 'A Two', '', '', 'SUP-NEW', 'Supervisor', 'TRUE']]);
    $this->artisan('hrm:import-supervisors', ['file' => $file])->assertSuccessful();

    $rows = DB::table('employee_supervisors')->where('employee_id', 'SUP-A2')->get();
    expect($rows)->toHaveCount(1)->and($rows->first()->supervisor_id)->toBe($new->id);
});

test('dry run writes nothing and bad rows fail loudly', function (): void {
    $boss = supUser('sup-boss3@example.com');
    supEmployee('SUP-B3', $boss->id);
    supEmployee('SUP-A3');

    $file = supWorkbook([
        ['SUP-A3', 'A Three', '', '', 'SUP-B3', 'Supervisor', 'TRUE'],
        ['SUP-A3', 'A Three', '', '', 'NOPE-404', 'Supervisor', 'TRUE'], // unknown boss
        ['SUP-A3', 'A Three', '', '', 'SUP-A3', 'Supervisor', 'TRUE'], // self-report
    ]);

    $this->artisan('hrm:import-supervisors', ['file' => $file, '--dry' => true])->assertFailed();
    expect(DB::table('employee_supervisors')->where('employee_id', 'SUP-A3')->count())->toBe(0);
});

test('a supervisor without a login is kept chart-only with a warning', function (): void {
    supEmployee('SUP-NOLOGIN'); // staff row, no user account
    supEmployee('SUP-A4');

    $file = supWorkbook([['SUP-A4', 'A Four', '', '', 'SUP-NOLOGIN', 'Supervisor', 'TRUE']]);
    $this->artisan('hrm:import-supervisors', ['file' => $file])
        ->expectsOutputToContain('no login')
        ->assertSuccessful();

    $row = DB::table('employee_supervisors')->where('employee_id', 'SUP-A4')->firstOrFail();
    expect($row->supervisor_id)->toBeNull()->and($row->supervisor_employee_id)->toBe('SUP-NOLOGIN');
});
