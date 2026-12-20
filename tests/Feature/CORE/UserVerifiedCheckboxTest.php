<?php

/**
 * D-UAT-02 — the "Email verified" checkbox on the admin Users screen.
 *
 * The box was wired end to end (form field, validation rule, controller
 * mapping to `email_verified_at`, the Edit screen reflects `verified`) but the
 * value was silently dropped: `email_verified_at` is deliberately not fillable
 * on the User model, so `create()` and `fill() + save()` in the repository
 * discarded it. An administrator ticking the box got "User created
 * successfully" and an unverified account.
 *
 * These tests go through the real HTTP endpoints with a real permission, like a
 * person clicking the checkbox would.
 */

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\CORE\Database\Seeders\CoreSeeder;
use Modules\CORE\Models\User;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(CoreSeeder::class);
});

/**
 * An administrator allowed to create and edit users.
 */
function uvfAdmin(): User
{
    static $sequence = 0;
    $sequence++;

    $role = Role::firstOrCreate(['name' => 'Users Admin', 'guard_name' => 'web']);
    $role->givePermissionTo(['users.view', 'users.create', 'users.update']);

    $user = User::forceCreate([
        'name' => "User Admin {$sequence}",
        'email' => "uvf-admin-{$sequence}@example.test",
        'password' => bcrypt('secret-password'),
        'email_verified_at' => now(),
    ]);
    $user->assignRole($role);

    return $user;
}

test('creating a user with the Email verified box ticked stores email_verified_at', function () {
    $this->actingAs(uvfAdmin())
        ->post(route('core.users.store'), [
            'name' => 'Verified Person',
            'email' => 'verified-person@example.test',
            'password' => 'a-long-password',
            'password_confirmation' => 'a-long-password',
            'roles' => [],
            'verified' => true,
        ])
        ->assertRedirect(route('core.users.index'));

    $user = User::where('email', 'verified-person@example.test')->firstOrFail();
    expect($user->email_verified_at)->not->toBeNull();
});

test('creating a user with the Email verified box unticked leaves email_verified_at empty', function () {
    $this->actingAs(uvfAdmin())
        ->post(route('core.users.store'), [
            'name' => 'Unverified Person',
            'email' => 'unverified-person@example.test',
            'password' => 'a-long-password',
            'password_confirmation' => 'a-long-password',
            'roles' => [],
            'verified' => false,
        ])
        ->assertRedirect(route('core.users.index'));

    $user = User::where('email', 'unverified-person@example.test')->firstOrFail();
    expect($user->email_verified_at)->toBeNull();
});

test('editing a user to tick Email verified stores the timestamp, and unticking clears it', function () {
    $admin = uvfAdmin();

    $this->actingAs($admin)
        ->post(route('core.users.store'), [
            'name' => 'Editable Person',
            'email' => 'editable-person@example.test',
            'password' => 'a-long-password',
            'password_confirmation' => 'a-long-password',
            'roles' => [],
            'verified' => false,
        ]);
    $user = User::where('email', 'editable-person@example.test')->firstOrFail();
    expect($user->email_verified_at)->toBeNull();

    $this->actingAs($admin)
        ->put(route('core.users.update', $user), [
            'name' => $user->name,
            'email' => $user->email,
            'password' => '',
            'password_confirmation' => '',
            'roles' => [],
            'verified' => true,
        ])
        ->assertRedirect(route('core.users.index'));

    expect($user->refresh()->email_verified_at)->not->toBeNull();

    $this->actingAs($admin)
        ->put(route('core.users.update', $user), [
            'name' => $user->name,
            'email' => $user->email,
            'password' => '',
            'password_confirmation' => '',
            'roles' => [],
            'verified' => false,
        ])
        ->assertRedirect(route('core.users.index'));

    expect($user->refresh()->email_verified_at)->toBeNull();
});