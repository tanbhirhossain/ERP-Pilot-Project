<?php

/**
 * Every `accounts.defaults.*_code` must exist in the chart the seeder ships.
 *
 * Found in a browser on landed costs: the Create screen says "Optional - defaults to 6000" and the
 * allocation step read `accounts.defaults.landed_cost_code` = '6000', but AccountsDemoSeeder's chart
 * had no account 6000 at all. Allocating LC-00001 against GRN-00016 failed with "the chart of
 * accounts has no account coded '6000'" - and the generic flash reduced that to "Something went
 * wrong". The default was a promise the shipped chart could not keep. (The domain message was good;
 * the chart was wrong.)
 *
 * This pins the contract for every default: if a default code names a posting account the ledger
 * needs, the seeder's chart must carry it with the right type and posting flag.
 */

use Modules\ACCOUNTS\Database\Seeders\AccountsDemoSeeder;
use Modules\ACCOUNTS\Models\Account;

test('the shipped chart carries every account code that accounts.defaults names', function () {
    $this->seed(AccountsDemoSeeder::class);

    $defaults = config('accounts.defaults');

    // group headers are codes too, and still need to exist in the tree; kit_output_code is null by design
    foreach ($defaults as $key => $code) {
        if (! str_ends_with($key, '_code')) {
            continue;
        }
        if ($code === null || $code === '') {
            continue; // optional by design (kit_output_code)
        }

        $account = Account::where('code', (string) $code)->first();

        expect($account)->not->toBeNull("accounts.defaults.{$key} names code {$code}, which the seeded chart does not have")
            ->and((bool) $account->is_active)->toBeTrue("account {$code} ({$key}) is inactive in the seeded chart");
    }

    // The landed cost default must be a posting expense account, not a group.
    $landed = Account::where('code', config('accounts.defaults.landed_cost_code'))->first();
    expect($landed->account_type)->toBe('expense')
        ->and((bool) $landed->is_posting)->toBeTrue()
        ->and((bool) $landed->is_group)->toBeFalse();
});
