<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\ACCOUNTS\Models\Account;
use Modules\ACCOUNTS\Models\Bank;
use Modules\ACCOUNTS\Services\BankService;
use Modules\ACCOUNTS\Services\JournalService;
use Modules\CORE\Database\Seeders\SuperAdminSeeder;
use Modules\CORE\Models\User;

uses(RefreshDatabase::class);

function duplicateBankFixture(): array
{
    $account = Account::create(['code' => 'DUP-BANK', 'name' => 'Bank ledger', 'account_type' => 'asset', 'nature' => 'debit', 'is_active' => true]);
    $other = Account::create(['code' => 'DUP-OFFSET', 'name' => 'Offset ledger', 'account_type' => 'asset', 'nature' => 'debit', 'is_active' => true]);
    $bank = Bank::create(['code' => 'DUP-1', 'name' => 'Existing bank', 'bank_name' => 'Existing', 'account_no' => 'DUP-1', 'account_id' => $account->id, 'is_active' => true]);

    return [$account, $other, $bank];
}

test('a second bank cannot claim an existing linked ledger account', function () {
    [$account] = duplicateBankFixture();
    $this->seed(SuperAdminSeeder::class);
    $admin = User::where('email', config('core.super_admin.email', 'admin@example.com'))->firstOrFail();
    $payload = ['name' => 'Second bank', 'code' => 'DUP-2', 'bank_name' => 'Second', 'account_no' => 'DUP-2', 'account_id' => $account->id, 'opening_balance' => 0];
    $this->actingAs($admin)->from(route('accounts.banks.create'))->post(route('accounts.banks.store'), $payload)->assertSessionHasErrors('account_id');
    expect(Bank::where('account_id', $account->id)->count())->toBe(1);
    expect(fn () => app(BankService::class)->create($payload))->toThrow(ValidationException::class);
    expect(Bank::where('account_id', $account->id)->count())->toBe(1);
});

test('posting refuses ambiguous legacy bank links and rolls back ledger effects', function () {
    config(['accounts.posting.require_fiscal_open' => false]);
    [$account, $other, $bank] = duplicateBankFixture();
    Bank::create(['code' => 'DUP-2', 'name' => 'Legacy duplicate', 'bank_name' => 'Second', 'account_no' => 'DUP-2', 'account_id' => $account->id, 'is_active' => true]);
    $journal = app(JournalService::class)->create(['journal_date' => '2026-10-01', 'type' => 'JV', 'status' => 'draft', 'lines' => [['account_id' => $account->id, 'debit' => 100, 'credit' => 0], ['account_id' => $other->id, 'debit' => 0, 'credit' => 100]]]);
    expect(fn () => app(JournalService::class)->post($journal))->toThrow(DomainException::class, 'multiple banks');
    expect($journal->fresh()->status)->toBe('draft')
        ->and(DB::table('acc_account_ledger')->where('journal_id', $journal->id)->count())->toBe(0)
        ->and(DB::table('acc_bank_transactions')->where('journal_id', $journal->id)->count())->toBe(0)
        ->and((float) $bank->fresh()->current_balance)->toBe(0.0);
});

test('a stale second post is rejected before it can duplicate ledger or bank movements', function () {
    config(['accounts.posting.require_fiscal_open' => false]);
    [$account, $other, $bank] = duplicateBankFixture();
    $svc = app(JournalService::class);
    $journal = $svc->create(['journal_date' => '2026-10-01', 'type' => 'JV', 'status' => 'draft', 'lines' => [['account_id' => $account->id, 'debit' => 100, 'credit' => 0], ['account_id' => $other->id, 'debit' => 0, 'credit' => 100]]]);
    $stale = $journal->fresh();
    $svc->post($journal);
    expect(fn () => $svc->post($stale))->toThrow(DomainException::class, 'Only draft journals can be posted');
    expect(DB::table('acc_account_ledger')->where('journal_id', $journal->id)->count())->toBe(2)
        ->and(DB::table('acc_bank_transactions')->where('journal_id', $journal->id)->count())->toBe(1)
        ->and((float) $bank->fresh()->current_balance)->toBe(100.0);
});

test('a stale second void is rejected without writing another reversal', function () {
    config(['accounts.posting.require_fiscal_open' => false]);
    [$account, $other, $bank] = duplicateBankFixture();
    $svc = app(JournalService::class);
    $journal = $svc->create(['journal_date' => '2026-10-01', 'type' => 'JV', 'status' => 'draft', 'lines' => [['account_id' => $account->id, 'debit' => 100, 'credit' => 0], ['account_id' => $other->id, 'debit' => 0, 'credit' => 100]]]);
    $posted = $svc->post($journal);
    $stale = $posted->fresh();
    $svc->void($posted, 'Test reversal');
    expect(fn () => $svc->void($stale, 'Duplicate'))->toThrow(DomainException::class, 'Only posted journals can be voided');
    expect(DB::table('acc_journals')->where('source_type', 'journal_void')->where('source_id', $journal->id)->count())->toBe(1)
        ->and((float) $bank->fresh()->current_balance)->toBe(0.0);
});
