<?php

/**
 * D-UAT-03 — fixed-asset categories must be manageable without FixedAssetSetupSeeder.
 * HTTP fixtures are created directly by the test only; live UAT setup remains role-specific UI.
 */

use Inertia\Testing\AssertableInertia as Assert;
use Modules\ACCOUNTS\Models\Account;
use Modules\ACCOUNTS\Models\AssetCategory;
use Modules\CORE\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

function d03amAccount(string $type, string $nature, bool $group = false, bool $active = true): Account
{
    static $counter = 0;
    $counter++;
    $code = 'D03'.strtoupper(substr(bin2hex(random_bytes(5)), 0, 8)).$counter;

    return Account::create([
        'code' => $code,
        'name' => 'D-UAT-03 '.$code,
        'account_type' => $type,
        'nature' => $nature,
        'is_group' => $group,
        'is_posting' => ! $group,
        'is_active' => $active,
        'currency' => 'BDT',
        'opening_balance' => 0,
    ]);
}

function d03amUser(array $permissions): User
{
    $suffix = bin2hex(random_bytes(5));
    $role = Role::create(['name' => 'D03 role '.$suffix, 'guard_name' => 'web']);
    foreach ($permissions as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        $role->givePermissionTo($permission);
    }

    $user = User::create([
        'name' => 'D-UAT-03 user',
        'email' => 'd03-'.$suffix.'@example.test',
        'password' => bcrypt('test-only-password'),
        'email_verified_at' => now(),
    ]);
    $user->assignRole($role);

    return $user;
}

function d03amPayload(array $overrides = []): array
{
    $gross = d03amAccount('asset', 'debit');
    $accumulated = d03amAccount('asset', 'credit');
    $expense = d03amAccount('expense', 'debit');

    return array_replace([
        'name' => 'IT Equipment UAT',
        'code' => 'uat-it',
        'asset_account_id' => $gross->id,
        'accum_dep_account_id' => $accumulated->id,
        'dep_expense_account_id' => $expense->id,
        'default_method' => 'straight_line',
        'default_useful_life_years' => 4,
        'default_salvage_pct' => 5,
        'default_db_factor' => 2,
        'notes' => 'D-UAT-03 UI-management route test',
    ], $overrides);
}

test('asset-category page is permission-gated and supplies only active posting accounts', function () {
    d03amAccount('asset', 'debit');
    d03amAccount('asset', 'credit');
    d03amAccount('expense', 'debit');
    d03amAccount('asset', 'debit', group: true);
    d03amAccount('asset', 'debit', active: false);

    $this->actingAs(d03amUser([]))
        ->get(route('accounts.assets.categories.index'))
        ->assertForbidden();

    $this->actingAs(d03amUser(['accounts.assets.view']))
        ->get(route('accounts.assets.categories.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('ACCOUNTS::Assets/Categories')
            ->where('canManage', false)
            ->has('categories', 0)
            ->has('accounts', 3));
});

test('a role with accounts.assets.manage can create a category without any business seeder', function () {
    $manager = d03amUser(['accounts.assets.manage']);
    $payload = d03amPayload(['name' => 'IT Equipment', 'code' => 'it-kit']);

    $this->actingAs($manager)
        ->post(route('accounts.assets.categories.store'), $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $category = AssetCategory::where('code', 'IT-KIT')->firstOrFail();
    expect($category->name)->toBe('IT Equipment')
        ->and($category->asset_account_id)->toBe($payload['asset_account_id'])
        ->and($category->accum_dep_account_id)->toBe($payload['accum_dep_account_id'])
        ->and($category->dep_expense_account_id)->toBe($payload['dep_expense_account_id'])
        ->and($category->is_active)->toBeTrue()
        ->and($category->created_by)->toBe($manager->id);
});

test('a viewer cannot create or edit categories', function () {
    $viewer = d03amUser(['accounts.assets.view']);
    $category = AssetCategory::create(d03amPayload());

    $this->actingAs($viewer)
        ->post(route('accounts.assets.categories.store'), d03amPayload())
        ->assertForbidden();

    $this->actingAs($viewer)
        ->put(route('accounts.assets.categories.update', $category), d03amPayload(['name' => 'Not allowed']))
        ->assertForbidden();
});

test('category mappings reject group, inactive, and wrong-balance ledger accounts', function () {
    $manager = d03amUser(['accounts.assets.manage']);
    $valid = d03amPayload();
    $group = d03amAccount('asset', 'debit', group: true);
    $inactive = d03amAccount('asset', 'debit', active: false);
    $wrongNature = d03amAccount('asset', 'credit');

    $this->actingAs($manager)
        ->post(route('accounts.assets.categories.store'), array_replace($valid, ['asset_account_id' => $group->id]))
        ->assertSessionHasErrors('asset_account_id');

    $this->actingAs($manager)
        ->post(route('accounts.assets.categories.store'), array_replace($valid, ['asset_account_id' => $inactive->id]))
        ->assertSessionHasErrors('asset_account_id');

    $this->actingAs($manager)
        ->post(route('accounts.assets.categories.store'), array_replace($valid, ['asset_account_id' => $wrongNature->id]))
        ->assertSessionHasErrors('asset_account_id');

    expect(AssetCategory::count())->toBe(0);
});

test('category updates preserve unique-code rules and support deactivation', function () {
    $manager = d03amUser(['accounts.assets.manage']);
    $category = AssetCategory::create(d03amPayload(['name' => 'Old name', 'code' => 'OLD-CAT']));
    $payload = d03amPayload([
        'name' => 'Updated category',
        'code' => 'new-cat',
        'is_active' => false,
        'default_method' => 'declining_balance',
        'default_useful_life_years' => 8,
        'default_salvage_pct' => 10,
    ]);

    $this->actingAs($manager)
        ->put(route('accounts.assets.categories.update', $category), $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $category->refresh();
    expect($category->name)->toBe('Updated category')
        ->and($category->code)->toBe('NEW-CAT')
        ->and($category->default_method)->toBe('declining_balance')
        ->and($category->default_useful_life_years)->toBe(8)
        ->and((float) $category->default_salvage_pct)->toBe(10.0)
        ->and($category->is_active)->toBeFalse();
});

test('category code must be unique after normalization', function () {
    $manager = d03amUser(['accounts.assets.manage']);
    AssetCategory::create(d03amPayload(['code' => 'DUPLICATE']));

    $this->actingAs($manager)
        ->post(route('accounts.assets.categories.store'), d03amPayload(['code' => 'duplicate']))
        ->assertSessionHasErrors('code');

    expect(AssetCategory::count())->toBe(1);
});
