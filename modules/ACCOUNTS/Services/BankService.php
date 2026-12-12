<?php

namespace Modules\ACCOUNTS\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\ACCOUNTS\Interfaces\BankRepositoryInterface;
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
        return $this->repo->update($bank, $data);
    }

    public function delete(Bank $bank): void
    {
        $this->repo->delete($bank);
    }
}
