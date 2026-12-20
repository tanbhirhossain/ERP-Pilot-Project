<?php

namespace Modules\ACCOUNTS\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\ACCOUNTS\Interfaces\BankRepositoryInterface;
use Modules\ACCOUNTS\Models\Account;
use Modules\ACCOUNTS\Models\AccountLedger;
use Modules\ACCOUNTS\Models\Bank;
use Modules\CORE\Support\DataTableQuery;

class BankService
{
    public function __construct(private readonly BankRepositoryInterface $repo, private readonly OpeningBalanceService $openings) {}

    public function paginate(DataTableQuery $dt): LengthAwarePaginator
    {
        return $this->repo->paginate($dt);
    }

    public function exportBuilder(DataTableQuery $dt): Builder
    {
        return $this->repo->exportBuilder($dt);
    }

    public function findOrFail(int $id): Bank
    {
        return $this->repo->findOrFail($id);
    }

    public function options(?string $search, int $limit = 50): Collection
    {
        return $this->repo->options($search, $limit);
    }

    public function create(array $data): Bank
    {
        // SQA-061 — the form only asks for an opening balance, so a new bank must start
        // there. Without this current_balance kept the column default 0 while the bank
        // supposedly held the opening funds.
        // SQA-114 — current_balance is derived, never set: it starts at zero and the opening
        // journal below brings it to the opening via the posting hook. Seeding it here as
        // well would double-count the opening.
        $data['current_balance'] = 0;

        return DB::transaction(function () use ($data): Bank {
            if (! empty($data['account_id'])) {
                // Journal posting locks this same account before it assigns bank transactions.
                // Serialize bank creation with both postings and other bank creations so a GL
                // movement can never be attributed to an arbitrary bank sharing this account.
                Account::query()->lockForUpdate()->findOrFail($data['account_id']);
                if (Bank::query()->where('account_id', $data['account_id'])->exists()) {
                    throw ValidationException::withMessages([
                        'account_id' => 'This ledger account is already linked to a bank. Choose a separate account.',
                    ]);
                }
                if (AccountLedger::query()->where('account_id', $data['account_id'])->exists()) {
                    throw ValidationException::withMessages([
                        'account_id' => 'This ledger account already has posted history. A controlled bank take-on and reconciliation is required.',
                    ]);
                }
            }
            $bank = $this->repo->create($data);

            // SQA-101 — the opening must reach the linked GL account, not just the bank row:
            // without this the bank shows 10,000 while its COA account carries 0 and the trial
            // balance never sees the money. Posted as a take-on (Dr bank / Cr 3900) so the
            // books balance from day one.
            $opening = round((float) ($bank->opening_balance ?? 0), 2);
            if (abs($opening) > 0.005 && $bank->account_id) {
                $this->openings->postCoa('BANK-OPEN-'.$bank->id, now()->toDateString(), [
                    $opening > 0
                        ? ['account_id' => $bank->account_id, 'debit' => $opening, 'credit' => 0]
                        : ['account_id' => $bank->account_id, 'debit' => 0, 'credit' => -$opening],
                ]);
            }

            return $bank;
        });
    }

    public function update(Bank $bank, array $data): Bank
    {
        return DB::transaction(function () use ($bank, $data): Bank {
            // These fields have accounting consequences. Neither a hidden/read-only control nor
            // a crafted HTTP request or internal service call may rewrite them without journals.
            $locked = Bank::query()->lockForUpdate()->findOrFail($bank->id);
            $errors = [];
            if (array_key_exists('opening_balance', $data)
                && (! is_numeric($data['opening_balance']) || round((float) $data['opening_balance'], 2) !== round((float) $locked->opening_balance, 2))) {
                $errors['opening_balance'] = 'Opening balance cannot be changed here. An accounting adjustment is required.';
            }
            if (array_key_exists('account_id', $data) && (string) $data['account_id'] !== (string) $locked->account_id) {
                $errors['account_id'] = 'The linked ledger account cannot be changed here. An accounting migration is required.';
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
            // Even equivalent input is not written, preventing fractional or formatted values from
            // mutating the original amount, and avoiding stale form values overwriting financial data.
            unset($data['opening_balance'], $data['account_id']);

            return $this->repo->update($locked, $data);
        });
    }

    public function delete(Bank $bank): void
    {
        $this->repo->delete($bank);
    }
}
