<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Modules\ACCOUNTS\Models\Account;
use Modules\ACCOUNTS\Models\Bank;
use Modules\ACCOUNTS\Services\BankService;
use Modules\CORE\Database\Seeders\SuperAdminSeeder;
use Modules\CORE\Models\User;

uses(RefreshDatabase::class);

function bankImmutableFixture(): array
{
    $account = Account::create(['code' => 'IMM-1', 'name' => 'Original bank account', 'account_type' => 'asset', 'nature' => 'debit', 'is_active' => true]);
    $other = Account::create(['code' => 'IMM-2', 'name' => 'Other bank account', 'account_type' => 'asset', 'nature' => 'debit', 'is_active' => true]);
    $bank = Bank::create(['name' => 'Immutable bank', 'code' => 'IMB', 'bank_name' => 'Test bank', 'account_no' => 'IMM-123', 'account_id' => $account->id, 'opening_balance' => 100, 'current_balance' => 100, 'is_active' => true]);

    return [$bank, $other];
}

test('a bank update cannot silently rewrite opening balance or its linked ledger account', function () {
    $this->seed(SuperAdminSeeder::class);
    $admin = User::where('email', config('core.super_admin.email', 'admin@example.com'))->firstOrFail();
    [$bank, $other] = bankImmutableFixture();
    $payload = ['name' => $bank->name, 'code' => $bank->code, 'bank_name' => $bank->bank_name, 'account_no' => $bank->account_no, 'account_id' => $bank->account_id, 'opening_balance' => '100.00'];
    $this->actingAs($admin)->from(route('accounts.banks.edit', $bank))->put(route('accounts.banks.update', $bank), [...$payload, 'opening_balance' => 999])->assertSessionHasErrors('opening_balance');
    $this->put(route('accounts.banks.update', $bank), [...$payload, 'account_id' => $other->id])->assertSessionHasErrors('account_id');
    expect((float) $bank->fresh()->opening_balance)->toBe(100.0)->and((int) $bank->fresh()->account_id)->toBe((int) $payload['account_id']);
    $this->put(route('accounts.banks.update', $bank), [...$payload, 'bank_name' => 'Updated bank'])->assertSessionHasNoErrors();
    expect($bank->fresh()->bank_name)->toBe('Updated bank');
});

test('service callers cannot bypass bank financial field protection', function () {
    [$bank, $other] = bankImmutableFixture();
    expect(fn () => app(BankService::class)->update($bank, ['opening_balance' => 101]))->toThrow(ValidationException::class);
    expect(fn () => app(BankService::class)->update($bank, ['account_id' => $other->id]))->toThrow(ValidationException::class);
});
