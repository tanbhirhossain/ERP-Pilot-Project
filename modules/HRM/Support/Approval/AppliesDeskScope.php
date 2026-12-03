<?php

namespace Modules\HRM\Support\Approval;

use Illuminate\Database\Eloquent\Builder;

/**
 * Constrains a Pending-rows query to one viewer's desk (see DeskScope).
 *
 * Deliberately join-free: the current stage resolves through a correlated
 * subquery, so the caller's selects, sorts and pagination are untouched and
 * no column ever goes ambiguous. Both flows share it — overtime passes its
 * workflow table, leave passes its own.
 */
trait AppliesDeskScope
{
    protected function applyDeskScope(
        Builder $query,
        DeskScope $scope,
        string $workflowTable,
        string $workflowFk,
        string $idColumn,
        string $employeeColumn,
    ): void {
        if ($scope->full) {
            return;
        }

        // Rows without a workflow row sit at stage 0 — same as the engine.
        $stage = "coalesce((select w.current_stage from {$workflowTable} w where w.{$workflowFk} = {$idColumn}), 0)";

        $query->where(function (Builder $group) use ($scope, $stage, $employeeColumn): void {
            // 1. Supervisor positions: my team's rows sitting at one.
            if ($scope->team !== [] && $scope->supPositions !== []) {
                $group->orWhere(function (Builder $s) use ($scope, $stage, $employeeColumn): void {
                    $s->whereIn($employeeColumn, $scope->team)
                        ->whereRaw($stage.' in ('.$this->deskPlaceholders($scope->supPositions).')', $scope->supPositions);
                });
            }

            // 2. Role positions I hold.
            if ($scope->rolePositions !== []) {
                $group->orWhereRaw($stage.' in ('.$this->deskPlaceholders($scope->rolePositions).')', $scope->rolePositions);
            }

            // 3. Fallback: stages resolving to nobody stay with the desk holders.
            if ($scope->fallbackMember) {
                $group->orWhere(function (Builder $f) use ($scope, $stage, $employeeColumn): void {
                    if ($scope->noChain) {
                        // Legacy single stage: the desk decides everything.
                        $f->whereRaw('1 = 1');

                        return;
                    }

                    // A position whose definition was removed from the live chain.
                    $f->whereRaw($stage.' >= ?', [$scope->chainCount]);

                    // A supervisor position with an unmapped applicant.
                    if ($scope->supPositions !== []) {
                        $f->orWhere(function (Builder $u) use ($scope, $stage, $employeeColumn): void {
                            $u->whereRaw($stage.' in ('.$this->deskPlaceholders($scope->supPositions).')', $scope->supPositions)
                                ->whereNotExists(function ($m) use ($employeeColumn): void {
                                    $m->selectRaw('1')->from('employee_supervisors')
                                        ->whereColumn('employee_supervisors.employee_id', $employeeColumn)
                                        ->where('employee_supervisors.is_active', true)
                                        ->where('employee_supervisors.supervisor_id', '>', 0);
                                });
                        });
                    }

                    // A role position nobody holds.
                    if ($scope->emptyRolePositions !== []) {
                        $f->orWhereRaw($stage.' in ('.$this->deskPlaceholders($scope->emptyRolePositions).')', $scope->emptyRolePositions);
                    }
                });
            }
        });
    }

    /** @param  list<int>  $values */
    private function deskPlaceholders(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }
}
