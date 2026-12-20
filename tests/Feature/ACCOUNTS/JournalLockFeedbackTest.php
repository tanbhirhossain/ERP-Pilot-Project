<?php

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\ACCOUNTS\Models\Journal;
use Modules\ACCOUNTS\Services\JournalService;
use Modules\CORE\Database\Seeders\SuperAdminSeeder;
use Modules\CORE\Models\User;

uses(RefreshDatabase::class);

function busyJournalFailure(int $sqliteCode): QueryException
{
    $previous = new PDOException('database is locked');
    $previous->errorInfo = ['HY000', $sqliteCode, 'database is locked'];

    return new QueryException('sqlite', 'update acc_journals', [], $previous);
}

test('a concurrent SQLite journal write gives the user safe retry instructions', function (string $operation, int $code) {
    $this->seed(SuperAdminSeeder::class);
    $admin = User::where('email', config('core.super_admin.email', 'admin@example.com'))->firstOrFail();
    $journal = Journal::create(['journal_no' => 'LOCK-1', 'journal_date' => '2026-10-01', 'type' => 'JV', 'status' => $operation === 'post' ? 'draft' : 'posted', 'total_debit' => 10, 'total_credit' => 10]);
    $this->mock(JournalService::class, fn ($mock) => $mock->shouldReceive($operation)->once()->andThrow(busyJournalFailure($code)));
    $this->actingAs($admin)->from(route('accounts.journals.show', $journal))->post(route('accounts.journals.'.$operation, $journal), ['reason' => 'Test'])
        ->assertRedirect(route('accounts.journals.show', $journal))
        ->assertSessionHas('error', 'The ledger is busy. Refresh the journal and check its status before trying again.');
})->with([['post', 5], ['post', 517], ['void', 6]]);

test('other database errors are not hidden as a concurrency conflict', function () {
    $this->seed(SuperAdminSeeder::class);
    $admin = User::where('email', config('core.super_admin.email', 'admin@example.com'))->firstOrFail();
    $journal = Journal::create(['journal_no' => 'LOCK-2', 'journal_date' => '2026-10-01', 'type' => 'JV', 'status' => 'draft', 'total_debit' => 10, 'total_credit' => 10]);
    $this->mock(JournalService::class, fn ($mock) => $mock->shouldReceive('post')->once()->andThrow(busyJournalFailure(19)));
    $this->withoutExceptionHandling()->actingAs($admin);
    expect(fn () => $this->post(route('accounts.journals.post', $journal)))->toThrow(QueryException::class);
});
