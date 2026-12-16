<?php

/**
 * SQA-OBS-BONUS - the festival bonus runs table had no sortable column, and there was no route at
 * all to edit or delete a policy (a mis-saved policy could only be removed in the database) or to
 * discard a run that was generated in error.
 *
 * Helpers are prefixed `bns`; Pest loads every Feature file into one process.
 */

use Modules\CORE\Database\Seeders\SuperAdminSeeder;
use Modules\CORE\Models\User;
use Modules\PAYROLL\Models\FestivalBonusPolicy;
use Modules\PAYROLL\Models\FestivalBonusRun;

function bnsAdmin(): User
{
    test()->seed(SuperAdminSeeder::class);
    $admin = User::query()->where('email', config('core.super_admin.email', 'admin@example.com'))->firstOrFail();
    $admin->assignRole('Super Admin');

    return $admin;
}

function bnsPolicy(string $name, array $overrides = []): FestivalBonusPolicy
{
    return FestivalBonusPolicy::query()->create($overrides + [
        'name' => $name,
        'calculation_type' => 'fixed',
        'amount' => 5000,
        'calculation_base' => 'basic',
        'minimum_service_months' => 0,
        'bonuses_per_year' => 2,
        'is_active' => true,
    ]);
}

function bnsRun(FestivalBonusPolicy $policy, int $year, int $month, string $status, float $total = 0): FestivalBonusRun
{
    return FestivalBonusRun::query()->create([
        'festival_bonus_policy_id' => $policy->id,
        'pay_year' => $year,
        'pay_month' => $month,
        'status' => $status,
        'employee_count' => 1,
        'total_amount' => $total,
    ]);
}

test('a saved policy can be corrected and deactivated without touching the database', function (): void {
    $admin = bnsAdmin();
    $policy = bnsPolicy('Bns typo polcy');

    $this->actingAs($admin)->put(route('payroll.bonuses.policies.update', $policy->id), [
        'name' => 'Bns corrected policy',
        'calculation_type' => 'percentage',
        'amount' => 12.5,
        'calculation_base' => 'gross',
        'minimum_service_months' => 6,
        'bonuses_per_year' => 2,
        'is_active' => false,
    ])->assertSessionHasNoErrors()->assertRedirect();

    $policy->refresh();
    expect($policy->name)->toBe('Bns corrected policy')
        ->and($policy->calculation_type)->toBe('percentage')
        ->and((float) $policy->amount)->toBe(12.5)
        ->and($policy->calculation_base)->toBe('gross')
        ->and($policy->minimum_service_months)->toBe(6)
        ->and((bool) $policy->is_active)->toBeFalse();
});

test('renaming a policy to another policy\'s name is still refused on update', function (): void {
    $admin = bnsAdmin();
    bnsPolicy('Bns taken name');
    $other = bnsPolicy('Bns second policy');

    $this->actingAs($admin)->put(route('payroll.bonuses.policies.update', $other->id), [
        'name' => 'Bns taken name',
        'calculation_type' => 'fixed',
        'amount' => 5000,
        'calculation_base' => 'basic',
        'minimum_service_months' => 0,
        'bonuses_per_year' => 2,
    ])->assertSessionHasErrors('name');

    expect($other->fresh()->name)->toBe('Bns second policy');
});

test('a policy with no runs is deletable, a policy that has run is not', function (): void {
    $admin = bnsAdmin();

    $unused = bnsPolicy('Bns unused policy');
    $this->actingAs($admin)->delete(route('payroll.bonuses.policies.destroy', $unused->id))
        ->assertSessionHasNoErrors();
    expect(FestivalBonusPolicy::query()->find($unused->id))->toBeNull();

    // A used policy is protected by a restrictOnDelete foreign key; the service must refuse with
    // a readable sentence rather than let the database throw.
    $used = bnsPolicy('Bns used policy');
    bnsRun($used, 2026, 10, 'generated', 5000);

    $this->actingAs($admin)->delete(route('payroll.bonuses.policies.destroy', $used->id))
        ->assertSessionHas('error');
    expect(FestivalBonusPolicy::query()->find($used->id))->not->toBeNull();
});

test('an unreleased run can be discarded, a released run cannot', function (): void {
    $admin = bnsAdmin();
    $policy = bnsPolicy('Bns discard policy');
    $generated = bnsRun($policy, 2026, 9, 'generated', 5000);
    $draft = bnsRun($policy, 2026, 10, 'draft', 0);
    $released = bnsRun($policy, 2026, 11, 'released', 6000);

    $this->actingAs($admin)->delete(route('payroll.bonuses.destroy', $generated->id))->assertSessionHasNoErrors();
    $this->actingAs($admin)->delete(route('payroll.bonuses.destroy', $draft->id))->assertSessionHasNoErrors();
    expect(FestivalBonusRun::query()->find($generated->id))->toBeNull()
        ->and(FestivalBonusRun::query()->find($draft->id))->toBeNull();

    // Released is money in the ledger: refused, with a message, and the row stays.
    $this->actingAs($admin)->delete(route('payroll.bonuses.destroy', $released->id))->assertSessionHas('error');
    expect(FestivalBonusRun::query()->find($released->id))->not->toBeNull();
});

test('the runs table sorts on a whitelisted key and ignores anything else', function (): void {
    $admin = bnsAdmin();
    $policy = bnsPolicy('Bns sort policy');
    bnsRun($policy, 2024, 5, 'generated', 9000);
    bnsRun($policy, 2026, 5, 'released', 1000);

    $asc = $this->actingAs($admin)->get(route('payroll.bonuses.index', ['sort' => 'period', 'dir' => 'asc']));
    $asc->assertOk();
    $rows = collect($asc->viewData('page')['props']['runs']['data'] ?? []);
    expect($rows)->not->toBeEmpty();
    $periods = $rows->map(fn ($r) => sprintf('%04d-%02d', (int) $r['pay_year'], (int) $r['pay_month']))->all();
    $sorted = $periods;
    sort($sorted);
    expect($periods)->toBe($sorted);

    $byTotal = $this->actingAs($admin)->get(route('payroll.bonuses.index', ['sort' => 'total_amount', 'dir' => 'asc']));
    $byTotal->assertOk();
    $totals = collect($byTotal->viewData('page')['props']['runs']['data'] ?? [])->pluck('total_amount')->map(fn ($t) => (float) $t)->all();
    expect($totals)->toBe([1000.0, 9000.0]);

    // An invented column must not reach the query.
    $bogus = $this->actingAs($admin)->get(route('payroll.bonuses.index', ['sort' => 'evil_column', 'dir' => 'sideways']));
    $bogus->assertOk();
    expect($bogus->viewData('page')['props']['runs']['data'] ?? [])->not->toBeEmpty();
});
