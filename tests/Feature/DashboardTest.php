<?php

use App\Models\User;
use Illuminate\Support\Facades\Gate;

test('guests are redirected to the login page', function () {
    $response = $this->get('/dashboard');
    $response->assertRedirect('/login');
});

test('authenticated users land by access: dashboard holders on CORE, staff on My HR', function () {
    // Staff without the dashboard permission start at their My HR dashboard,
    // not at a CORE page that would 403 them into a modal right after login.
    $staff = User::factory()->create();
    $this->actingAs($staff)->get('/dashboard')->assertRedirect(route('hrm.my.dashboard'));

    Gate::before(fn ($actor, string $ability) => $actor instanceof User && $ability === 'dashboard.view' ? true : null);
    $holder = User::factory()->create();
    $this->actingAs($holder)->get('/dashboard')->assertRedirect(route('core.dashboard'));
});
