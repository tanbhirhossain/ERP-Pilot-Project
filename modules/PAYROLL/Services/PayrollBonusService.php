<?php

namespace Modules\PAYROLL\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Modules\PAYROLL\Actions\GenerateFestivalBonusRunAction;
use Modules\PAYROLL\Actions\ReleaseFestivalBonusRunAction;
use Modules\PAYROLL\Models\FestivalBonusPolicy;
use Modules\PAYROLL\Models\FestivalBonusRun;

final class PayrollBonusService
{
    public function __construct(
        private readonly GenerateFestivalBonusRunAction $runs,
        private readonly ReleaseFestivalBonusRunAction $release,
        private readonly PayrollJournalService $journals,
    ) {}

    public function policies()
    {
        return FestivalBonusPolicy::query()->latest('id')->get();
    }

    /**
     * Sort keys the runs table may use. `period` is not a column: the screen shows pay_year and
     * pay_month as one cell, so the key expands to both (SQA-OBS-BONUS).
     */
    public const RUN_SORTS = [
        'period' => ['pay_year', 'pay_month'],
        'employee_count' => ['employee_count'],
        'total_amount' => ['total_amount'],
        'status' => ['status'],
    ];

    public function recentRuns(int $perPage = 25, ?string $search = null, ?string $sort = null, string $dir = 'desc'): LengthAwarePaginator
    {
        $columns = $sort !== null && isset(self::RUN_SORTS[$sort]) ? self::RUN_SORTS[$sort] : null;
        $dir = strtolower($dir) === 'asc' ? 'asc' : 'desc';

        return FestivalBonusRun::query()
            ->with('policy:id,name')
            ->withCount('items')
            ->when($search, function ($q) use ($search): void {
                $needle = '%'.addcslashes(trim($search), '%_').'%';
                $q->where(fn ($g) => $g->where('pay_year', 'like', $needle)->orWhereHas('policy', fn ($p) => $p->where('name', 'like', $needle)));
            })
            ->when($columns, function ($q) use ($columns, $dir): void {
                foreach ($columns as $column) {
                    $q->orderBy($column, $dir);
                }
            })
            ->latest('id')
            ->paginate(min(100, max(1, $perPage)))
            ->withQueryString();
    }

    public function savePolicy(array $data): FestivalBonusPolicy
    {
        return FestivalBonusPolicy::query()->create($data);
    }

    /** @param  array<string, mixed>  $data */
    public function updatePolicy(FestivalBonusPolicy $policy, array $data): FestivalBonusPolicy
    {
        // Amounts already generated are snapshotted per item, so an edit changes future runs only.
        $policy->update($data);

        return $policy->refresh();
    }

    /**
     * A policy that has ever produced a run cannot be deleted: festival_bonus_runs holds a
     * restrictOnDelete foreign key, and a released run is a ledger posting. Deactivate it instead.
     */
    public function policyRunCount(FestivalBonusPolicy $policy): int
    {
        return FestivalBonusRun::query()->where('festival_bonus_policy_id', $policy->id)->count();
    }

    public function deletePolicy(FestivalBonusPolicy $policy): void
    {
        if ($this->policyRunCount($policy) > 0) {
            throw new \DomainException('This policy already has bonus runs and cannot be deleted; deactivate it instead.');
        }

        $policy->delete();
    }

    /**
     * Only an unreleased run may be deleted. A released run is money owed and has a ledger posting;
     * a generated run is a draft payout whose items can simply be recalculated or discarded.
     */
    public function deleteRun(FestivalBonusRun $run): void
    {
        if ($run->status === 'released') {
            throw new \DomainException('A released bonus run is a payout already in the ledger and cannot be deleted.');
        }

        $run->delete();
    }

    public function release(FestivalBonusRun $run, ?int $actorId): FestivalBonusRun
    {
        $released = $this->release->execute($run, $actorId);

        /*
         * A released bonus is money the company now owes, so it goes into the books here.
         * Nothing posted bonus at all before: `payroll_journal_posts.bonus_run_id` existed and was
         * never written, so releasing a run was an accounting no-op.
         *
         * Same policy as the settlement and the salary payment — record the failure, never block the
         * payout — and `pendingPostings()` makes an unposted run findable afterwards.
         */
        try {
            $this->journals->postBonus($released);
        } catch (\Throwable $e) {
            Log::error('Festival bonus released but not posted to the ledger', [
                'run_id' => $released->id,
                'amount' => $released->total_amount,
                'error' => $e->getMessage(),
            ]);
        }

        return $released->refresh();
    }

    /**
     * Released bonus runs with no ledger posting.
     *
     * @return Collection<int, FestivalBonusRun>
     */
    public function pendingPostings(): Collection
    {
        return FestivalBonusRun::query()
            ->where('status', 'released')
            ->whereNotExists(fn ($q) => $q->from('payroll_journal_posts')
                ->whereColumn('payroll_journal_posts.bonus_run_id', 'festival_bonus_runs.id')
                ->where('payroll_journal_posts.status', 'posted'))
            ->get();
    }

    public function generate(int $policyId, int $year, int $month, ?int $actorId): FestivalBonusRun
    {
        return $this->runs->execute($policyId, $year, $month, $actorId);
    }
}
