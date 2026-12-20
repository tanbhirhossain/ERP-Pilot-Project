<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Modules\ACCOUNTS\Models\Account;
use Modules\ACCOUNTS\Models\Bank;
use Modules\ACCOUNTS\Models\BankStatement;
use Modules\ACCOUNTS\Repositories\BankRepository;
use Modules\CORE\Database\Seeders\SuperAdminSeeder;
use Modules\CORE\Models\User;

uses(RefreshDatabase::class);

function bank105(): Bank
{
    $account = Account::create(['code' => 'TEST-105', 'name' => 'Test bank', 'account_type' => 'asset', 'nature' => 'debit', 'is_active' => true]);

    return Bank::create(['name' => 'Test Bank', 'code' => 'BANK105', 'bank_name' => 'Test', 'account_no' => '105', 'account_id' => $account->id, 'is_active' => true]);
}

test('a bank with imported statements cannot be deleted even without transactions', function () {
    $this->seed(SuperAdminSeeder::class);
    $admin = User::query()->where('email', config('core.super_admin.email', 'admin@example.com'))->firstOrFail();
    $bank = bank105();
    $statement = BankStatement::create(['bank_id' => $bank->id, 'txn_date' => '2026-11-01', 'amount' => 100, 'description' => 'Test']);
    $this->actingAs($admin)->from(route('accounts.banks.index'))->delete(route('accounts.banks.destroy', $bank))
        ->assertRedirect(route('accounts.banks.index'))->assertSessionHas('error', 'Cannot delete bank with imported statements. Deactivate instead.');
    expect($bank->fresh())->not->toBeNull()
        ->and(BankStatement::find($statement->id))->not->toBeNull();
});

test('a bank with no statements or transactions can still be deleted', function () {
    $bank = bank105();
    app(BankRepository::class)->delete($bank);
    expect(Bank::find($bank->id))->toBeNull()
        ->and(Bank::withTrashed()->find($bank->id))->not->toBeNull();
});

test('imported statement lines stop a later delete', function () {
    $this->seed(SuperAdminSeeder::class);
    $admin = User::query()->where('email', config('core.super_admin.email', 'admin@example.com'))->firstOrFail();
    $bank = bank105();
    $csv = UploadedFile::fake()->createWithContent('statement.csv', "date,description,reference,amount,balance\n2026-11-01,Test,REF105,100,100\n");
    $this->actingAs($admin)->from(route('accounts.banks.reconcile'))->post(route('accounts.banks.reconcile.import'), ['bank_id' => $bank->id, 'file' => $csv])->assertRedirect()->assertSessionHasNoErrors();
    expect($bank->statements()->count())->toBe(1);
    $this->delete(route('accounts.banks.destroy', $bank))->assertSessionHas('error', 'Cannot delete bank with imported statements. Deactivate instead.');
    expect($bank->fresh())->not->toBeNull();
});
