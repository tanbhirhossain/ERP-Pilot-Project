<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\ACCOUNTS\Models\Payable;
use Modules\ACCOUNTS\Models\Receivable;
use Modules\CORE\Database\Seeders\SuperAdminSeeder;
use Modules\CORE\Models\User;
use Modules\PARTNER\Models\Partner;

uses(RefreshDatabase::class);

function filter108User(): User
{
    test()->seed(SuperAdminSeeder::class);

    return User::query()->where('email', config('core.super_admin.email', 'admin@example.com'))->firstOrFail();
}

test('payables and receivables search, status and pagination are server-side', function (string $kind) {
    $this->actingAs(filter108User());
    $partner = Partner::create(['partner_code' => 'TEST-108-A', 'name' => 'Unique Partner Alpha', 'type' => $kind === 'payables' ? 'vendor' : 'customer', 'is_active' => true]);
    $journal = DB::table('acc_journals')->insertGetId(['journal_no' => 'JV-SEARCH-108', 'journal_date' => '2026-10-01', 'type' => 'JV', 'status' => 'posted']);
    $model = $kind === 'payables' ? Payable::class : Receivable::class;
    $column = $kind === 'payables' ? 'bill_no' : 'invoice_no';
    $model::create(['partner_id' => $partner->id, 'journal_id' => $journal, $column => 'DOC-UNIQUE-108', 'amount' => 100, 'status' => 'open']);
    $model::create(['partner_id' => $partner->id, 'journal_id' => $journal, $column => 'DOC-PAID-108', 'amount' => 200, 'status' => 'paid']);
    $route = $kind === 'payables' ? 'accounts.payables.index' : 'accounts.receivables.index';
    foreach (['DOC-UNIQUE-108', 'Unique Partner Alpha', 'JV-SEARCH-108'] as $search) {
        $this->get(route($route, ['search' => $search, 'status' => 'open']))->assertOk()
            ->assertInertia(fn ($page) => $page->where("{$kind}.total", 1)->where("{$kind}.data.0.status", 'open')->where('filters.search', $search)->where('filters.status', 'open'));
    }
    $this->get(route($route, ['search' => 'NO-MATCH-108']))->assertOk()->assertInertia(fn ($page) => $page->where("{$kind}.total", 0));
    foreach (range(1, 21) as $number) {
        $model::create(['partner_id' => $partner->id, 'journal_id' => $journal, $column => 'PAGE-108-'.$number, 'amount' => 10, 'status' => 'paid']);
    }
    $this->get(route($route, ['status' => 'paid', 'page' => 2]))->assertOk()
        ->assertInertia(fn ($page) => $page->where("{$kind}.total", 22)->where("{$kind}.current_page", 2)->has("{$kind}.data", 2)->where('filters.status', 'paid'));
    $this->getJson(route($route, ['status' => 'not-a-status']))->assertUnprocessable();
})->with(['payables', 'receivables']);
