<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\ACCOUNTS\Models\Account;
use Modules\ACCOUNTS\Models\Bank;
use Modules\ACCOUNTS\Services\BankService;
use Modules\ACCOUNTS\Services\JournalService;

uses(RefreshDatabase::class);

test('linking a new bank to an account with prior journal history is refused instead of hiding the old bank balance', function () {
    config(['accounts.posting.require_fiscal_open' => false]);
    $account = Account::create(['code' => 'HIST-BANK', 'name' => 'Historical ledger', 'account_type' => 'asset', 'nature' => 'debit', 'is_active' => true]);
    $offset = Account::create(['code' => 'HIST-OTHER', 'name' => 'Historical offset', 'account_type' => 'asset', 'nature' => 'debit', 'is_active' => true]);
    $service = app(JournalService::class);
    $journal = $service->create(['journal_date' => '2026-10-01', 'type' => 'JV', 'status' => 'draft', 'lines' => [['account_id' => $account->id, 'debit' => 100, 'credit' => 0], ['account_id' => $offset->id, 'debit' => 0, 'credit' => 100]]]);
    $service->post($journal);
    $data = ['name' => 'History bank', 'code' => 'HIST', 'bank_name' => 'History', 'account_no' => 'HIST', 'account_id' => $account->id, 'opening_balance' => 0];
    expect(fn () => app(BankService::class)->create($data))->toThrow(ValidationException::class);
    expect(Bank::where('account_id', $account->id)->exists())->toBeFalse();
});

test('a new bank can still link an unused ledger account', function () {
    $account = Account::create(['code' => 'UNUSED-BANK', 'name' => 'Unused bank account', 'account_type' => 'asset', 'nature' => 'debit', 'is_active' => true]);
    $bank = app(BankService::class)->create(['name' => 'Unused bank', 'code' => 'UNUSED', 'bank_name' => 'Unused', 'account_no' => 'UNUSED', 'account_id' => $account->id, 'opening_balance' => 0]);
    expect((int) $bank->account_id)->toBe($account->id)->and((float) $bank->current_balance)->toBe(0.0);
});

test('a new bank opening posts once to its unused ledger account', function () {
    config(['accounts.posting.require_fiscal_open' => false]);
    $account = Account::create(['code' => 'NEW-BANK', 'name' => 'New bank account', 'account_type' => 'asset', 'nature' => 'debit', 'is_active' => true]);
    Account::create(['code' => '3900', 'name' => 'Opening equity', 'account_type' => 'equity', 'nature' => 'credit', 'is_active' => true]);
    $bank = app(BankService::class)->create(['name' => 'New bank', 'code' => 'NEW', 'bank_name' => 'New', 'account_no' => 'NEW', 'account_id' => $account->id, 'opening_balance' => 125]);
    expect((float) $bank->fresh()->current_balance)->toBe(125.0)
        ->and((float) DB::table('acc_account_ledger')->where('account_id', $account->id)->sum('debit'))->toBe(125.0)
        ->and(DB::table('acc_bank_transactions')->where('bank_id', $bank->id)->count())->toBe(1);
});
