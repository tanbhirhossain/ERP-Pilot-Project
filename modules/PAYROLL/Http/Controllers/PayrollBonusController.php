<?php

namespace Modules\PAYROLL\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\CORE\Support\PaginatedResource;
use Modules\PAYROLL\Models\FestivalBonusPolicy;
use Modules\PAYROLL\Models\FestivalBonusRun;
use Modules\PAYROLL\Services\PayrollBonusService;

final class PayrollBonusController extends Controller
{
    public function index(Request $request, PayrollBonusService $bonuses): Response
    {
        // SQA-OBS-BONUS: the runs table had no sortable column. The whitelist is
        // PayrollBonusService::RUN_SORTS; an unknown key degrades to newest-first (SQA-036).
        $sort = $request->input('sort');
        $sort = is_string($sort) && array_key_exists($sort, PayrollBonusService::RUN_SORTS) ? $sort : null;
        $dir = strtolower((string) $request->input('dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        return Inertia::render('PAYROLL::Bonuses/Index', [
            'policies' => $bonuses->policies(),
            'runs' => PaginatedResource::from($bonuses->recentRuns($request->integer('per_page', 25), $request->input('search'), $sort, $dir)->through(fn ($row) => $row->toArray())),
            'defaultYear' => (int) now()->format('Y'),
            'defaultMonth' => (int) now()->format('m'),
            'unposted' => $bonuses->pendingPostings()->count(),
        ]);
    }

    public function storePolicy(Request $request, PayrollBonusService $bonuses): RedirectResponse
    {
        $data = $request->validate($this->policyRules());
        $bonuses->savePolicy($data + ['is_active' => true]);

        return back()->with('success', 'Festival bonus policy saved.');
    }

    /** SQA-OBS-BONUS: a mis-saved policy could only be fixed in the database. */
    public function updatePolicy(Request $request, FestivalBonusPolicy $policy, PayrollBonusService $bonuses): RedirectResponse
    {
        $data = $request->validate($this->policyRules($policy->id) + [
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $bonuses->updatePolicy($policy, $data);

        return back()->with('success', 'Festival bonus policy updated. Runs already generated keep the amounts they were calculated with.');
    }

    public function destroyPolicy(FestivalBonusPolicy $policy, PayrollBonusService $bonuses): RedirectResponse
    {
        try {
            $bonuses->deletePolicy($policy);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Festival bonus policy deleted.');
    }

    public function destroyRun(FestivalBonusRun $run, PayrollBonusService $bonuses): RedirectResponse
    {
        try {
            $bonuses->deleteRun($run);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Unreleased bonus run discarded.');
    }

    /** @return array<string, mixed> */
    private function policyRules(?int $ignoreId = null): array
    {
        return [
            'name' => ['required', 'string', 'max:150', Rule::unique('festival_bonus_policies', 'name')->ignore($ignoreId)],
            'calculation_type' => ['required', 'in:fixed,percentage'],
            'amount' => ['required', 'numeric', 'min:0'],
            'calculation_base' => ['required', 'in:basic,gross'],
            'minimum_service_months' => ['required', 'integer', 'min:0', 'max:600'],
            'bonuses_per_year' => ['required', 'integer', 'between:1,12'],
        ];
    }

    public function release(Request $request, FestivalBonusRun $run, PayrollBonusService $bonuses): RedirectResponse
    {
        $bonuses->release($run, $request->user()?->id);

        return back()->with('success', 'Festival bonus run released for payout.');
    }

    public function generate(Request $request, PayrollBonusService $bonuses): RedirectResponse
    {
        $data = $request->validate([
            'festival_bonus_policy_id' => ['required', 'exists:festival_bonus_policies,id'],
            'pay_year' => ['required', 'integer', 'between:2000,2100'],
            'pay_month' => ['required', 'integer', 'between:1,12'],
        ]);
        $run = $bonuses->generate((int) $data['festival_bonus_policy_id'], (int) $data['pay_year'], (int) $data['pay_month'], $request->user()?->id);

        return back()->with('success', 'Festival bonus run #'.$run->id.' generated for '.$run->employee_count.' employees.');
    }
}
