<?php

/**
 * D-UAT-07 — the bulk import preview/commit endpoints.
 *
 * The existing Phase 1 tests exercised ImportService directly with a temp file
 * and passed. The HTTP layer between the browser and the service was never
 * tested, and it was broken: `$file->store('imports')` writes to the `local`
 * disk, which Laravel 11 roots at `storage/app/private`, while the controller
 * read the file back from `storage_path('app/'.$path)`. The file was one
 * directory away from where it was looked for, so every "Preview" click in the
 * UI answered "Server error". Found the first time a CSV was uploaded through
 * /core/imports during the human UAT (chart-of-accounts take-on).
 *
 * These tests go through the real routes with a real UploadedFile.
 */

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\CORE\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function uitImportAdmin(): User
{
    static $sequence = 0;
    $sequence++;

    $role = Role::firstOrCreate(['name' => 'Import Admin', 'guard_name' => 'web']);
    foreach (['dashboard.view', 'imports.manage', 'accounts.coa.manage'] as $p) {
        Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
    }
    $role->givePermissionTo(['dashboard.view', 'imports.manage', 'accounts.coa.manage']);

    $user = User::forceCreate([
        'name' => "Import Admin {$sequence}",
        'email' => "uit-import-{$sequence}@example.test",
        'password' => bcrypt('secret-password'),
        'email_verified_at' => now(),
    ]);
    $user->assignRole($role);

    return $user;
}

function uitCsv(string $body): UploadedFile
{
    return UploadedFile::fake()->createWithContent('coa.csv', $body);
}

test('previewing an uploaded chart-of-accounts CSV succeeds and writes nothing', function () {
    $csv = "code,name,account_type,nature,parent_code,posting\n"
        . "9000,Import Test Root,asset,debit,,no\n"
        . "9001,Import Test Child,asset,debit,9000,yes\n";

    $this->actingAs(uitImportAdmin())
        ->post(route('core.imports.preview', ['type' => 'coa']), ['file' => uitCsv($csv)])
        ->assertRedirect()
        ->assertSessionHas('preview');

    $preview = session('preview');
    expect($preview['rows'])->toBe(2)
        ->and($preview['valid'])->toBeTrue();

    expect(\Modules\ACCOUNTS\Models\Account::where('code', '9001')->exists())->toBeFalse();
});

test('committing after a successful preview imports the rows', function () {
    $csv = "code,name,account_type,nature,parent_code,posting\n"
        . "9100,Import Commit Root,asset,debit,,no\n"
        . "9101,Import Commit Child,asset,debit,9100,yes\n";

    $admin = uitImportAdmin();

    $this->actingAs($admin)->post(route('core.imports.preview', ['type' => 'coa']), ['file' => uitCsv($csv)])->assertRedirect();

    $this->actingAs($admin)->post(route('core.imports.commit', ['type' => 'coa']))->assertRedirect();

    $child = \Modules\ACCOUNTS\Models\Account::where('code', '9101')->first();
    expect($child)->not->toBeNull();
    $parent = \Modules\ACCOUNTS\Models\Account::where('code', '9100')->first();
    expect($child->parent_id)->toBe($parent->id);
});

test('a CSV with a bad row previews as invalid and commits nothing', function () {
    $csv = "code,name,account_type,nature,parent_code,posting\n"
        . "9200,,not-a-type,nonsense,,yes\n";

    $admin = uitImportAdmin();
    $this->actingAs($admin)->post(route('core.imports.preview', ['type' => 'coa']), ['file' => uitCsv($csv)])->assertRedirect();

    $preview = session('preview');
    expect($preview['valid'])->toBeFalse()
        ->and($preview['errors'])->not->toBe([]);

    $this->actingAs($admin)->post(route('core.imports.commit', ['type' => 'coa']))->assertRedirect();
    expect(\Modules\ACCOUNTS\Models\Account::where('code', '9200')->exists())->toBeFalse();
});