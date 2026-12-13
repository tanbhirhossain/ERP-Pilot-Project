<?php

namespace Modules\ACCOUNTS\Repositories;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\ACCOUNTS\Interfaces\JournalRepositoryInterface;
use Modules\ACCOUNTS\Models\Journal;
use Modules\CORE\Repositories\Concerns\BuildsDatatableQueries;
use Modules\CORE\Support\DataTableQuery;

class JournalRepository implements JournalRepositoryInterface
{
    use BuildsDatatableQueries;

    public function paginate(DataTableQuery $dt, ?array $onlyTypes = null): LengthAwarePaginator
    {
        $q = $this->baseQuery();
        if ($onlyTypes !== null) {
            $q->whereIn('acc_journals.type', $onlyTypes);
        }
        $this->applyDataTable($q, $dt, $this->searchColumns(), $this->sortable(), $this->filters());

        return $q->paginate($dt->perPage, ['*'], 'page', $dt->page)->withQueryString();
    }

    public function exportBuilder(DataTableQuery $dt): Builder
    {
        $q = $this->baseQuery();
        $this->applyDataTable($q, $dt, $this->searchColumns(), $this->sortable(), $this->filters());

        return $q;
    }

    public function findOrFail(int $id): Journal
    {
        return Journal::with(['lines.account', 'fiscalYear', 'fiscalPeriod'])->findOrFail($id);
    }

    /**
     * Coerce a line's debit and credit to floats.
     *
     * `acc_journal_lines.debit`/`credit` are `numeric NOT NULL DEFAULT '0'`, but a column default
     * only applies when the key is *omitted* from the INSERT. A line uses one side or the other,
     * and both the journal UI (typing a debit clears the credit) and `createFromDto()` legitimately
     * submit `null` for the unused side — `StoreJournalRequest` even declares those fields
     * `nullable`. Forwarded verbatim, that violated the constraint, and since `store()` catches
     * only `DomainException` the failure surfaced as a 500 instead of a flashed error.
     *
     * Normalising here covers every path at once: `create()` and `update()`, the web form and the
     * internal posting DTO.
     *
     * @param  array<int, array<string, mixed>|object>  $lines
     * @return array<int, array<string, mixed>|object>
     */
    private function normalizeLines(array $lines): array
    {
        foreach ($lines as &$line) {
            if (is_array($line)) {
                $line['debit'] = (float) ($line['debit'] ?? 0);
                $line['credit'] = (float) ($line['credit'] ?? 0);
            } elseif (is_object($line)) {
                $line->debit = (float) ($line->debit ?? 0);
                $line->credit = (float) ($line->credit ?? 0);
            }
        }
        unset($line);

        return $lines;
    }

    public function create(array $data): Journal
    {
        return DB::transaction(function () use ($data): Journal {
            $lines = $this->normalizeLines($data['lines'] ?? []);
            unset($data['lines']);
            $data['journal_no'] = $this->nextJournalNo($data['type'] ?? 'JV');
            $data['created_by'] = auth()->id();
            $journal = Journal::create($data);
            foreach ($lines as $idx => $line) {
                $line['line_no'] = $idx + 1;
                $journal->lines()->create($line);
            }

            return $journal->load('lines');
        });
    }

    public function update(Journal $journal, array $data): Journal
    {
        if (! $journal->isDraft()) {
            throw new \DomainException('Only draft journals can be edited. Void and recreate if needed.');
        }

        return DB::transaction(function () use ($journal, $data): Journal {
            $lines = $data['lines'] === null ? null : $this->normalizeLines($data['lines']);
            unset($data['lines']);
            if ($lines !== null) {
                $journal->lines()->delete();
                foreach ($lines as $idx => $line) {
                    $line['line_no'] = $idx + 1;
                    $journal->lines()->create($line);
                }
            }
            $journal->update($data);

            return $journal->load('lines');
        });
    }

    public function delete(Journal $journal): void
    {
        if ($journal->isPosted()) {
            throw new \DomainException('Posted journal cannot be deleted. Void it instead.');
        }
        $journal->lines()->delete();
        $journal->delete();
    }

    public function nextJournalNo(string $prefix): string
    {
        $pad = (int) config('accounts.code.pad', 5);
        $pref = strtoupper($prefix).'-';

        return DB::transaction(function () use ($pref, $pad): string {
            // Soft-deleted rows still occupy their journal_no under the UNIQUE index, so the
            // next number must exceed every number ever issued — otherwise deleting the
            // latest draft bricks all future numbering with a deterministic collision.
            $last = Journal::withTrashed()->where('journal_no', 'like', $pref.'%')->lockForUpdate()->orderByDesc('id')->value('journal_no');
            $n = $last ? ((int) substr($last, strlen($pref)) + 1) : 1;

            return $pref.str_pad((string) $n, $pad, '0', STR_PAD_LEFT);
        });
    }

    private function baseQuery(): Builder
    {
        return Journal::query()->with(['lines.account'])->withCount('lines');
    }

    private function searchColumns(): array
    {
        return ['acc_journals.journal_no', 'acc_journals.reference_no', 'acc_journals.narration'];
    }

    private function sortable(): array
    {
        return ['journal_no' => 'acc_journals.journal_no', 'journal_date' => 'acc_journals.journal_date', 'type' => 'acc_journals.type', 'status' => 'acc_journals.status', 'created_at' => 'acc_journals.created_at'];
    }

    private function filters(): array
    {
        return [
            'type' => fn (Builder $q, string $v) => $q->where('acc_journals.type', $v),
            'status' => fn (Builder $q, string $v) => $q->where('acc_journals.status', $v),
            'fiscal_year_id' => fn (Builder $q, string $v) => $q->where('acc_journals.fiscal_year_id', $v),
            'date_from' => fn (Builder $q, string $v) => $q->whereDate('acc_journals.journal_date', '>=', $v),
            'date_to' => fn (Builder $q, string $v) => $q->whereDate('acc_journals.journal_date', '<=', $v),
        ];
    }
}
