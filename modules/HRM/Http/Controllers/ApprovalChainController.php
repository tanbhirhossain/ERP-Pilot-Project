<?php

namespace Modules\HRM\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\CORE\Models\Role;
use Modules\CORE\Models\User;
use Modules\HRM\Database\Seeders\ApprovalChainSeeder;
use Modules\HRM\Interfaces\Approval\ApprovalChainRepositoryInterface;
use Modules\HRM\Models\Leave\LeaveRequest;
use Modules\HRM\Models\Roster\RosterOvertime;
use Modules\HRM\Support\Approval\ChainStepValidator;

/**
 * The web flow-builder for the dynamic approval chains.
 *
 * Same steps contract as the API (ChainStepValidator), same repository
 * underneath: HR adds, removes and reorders stages here instead of calling
 * endpoints. Steps are positions — a request sitting at position N is
 * decided by whoever the LIVE chain names at N, so removing a stage pulls
 * in-flight requests forward past it rather than stranding them.
 */
class ApprovalChainController extends Controller
{
    public function __construct(private readonly ApprovalChainRepositoryInterface $chains) {}

    public function index(): Response
    {
        // Reading needs view OR manage — whoever may edit may always open.
        abort_unless(
            auth()->user()?->can(ApprovalChainSeeder::PERM_VIEW)
            || auth()->user()?->can(ApprovalChainSeeder::PERM_MANAGE),
            403
        );

        $chains = $this->chains->allWithSteps()->map(fn ($chain): array => [
            'key' => $chain->key,
            'name' => $chain->name,
            'is_active' => (bool) $chain->is_active,
            'steps' => collect($chain->steps)->sortBy('position')->values()->map(fn ($step): array => [
                'stage_key' => $step->stage_key,
                'stage_label' => $step->stage_label,
                'resolver' => $step->resolver,
                'role_name' => $step->role_name,
            ])->all(),
        ])->values()->all();

        $roles = Role::orderBy('name')->pluck('name')->all();
        $holders = [];

        foreach ($roles as $role) {
            $holders[$role] = User::role($role)->count();
        }

        return Inertia::render('HRM::ApprovalChains/Index', [
            'chains' => $chains,
            'stageKeys' => $this->chains->stageKeys(),
            'resolvers' => $this->chains->resolvers(),
            'roleOptions' => $roles,
            'roleHolders' => $holders,
            'pending' => [
                'leave' => LeaveRequest::where('status', 'Pending')->count(),
                'overtime' => RosterOvertime::where('status', 'Pending')->count(),
            ],
            'canManage' => (bool) auth()->user()?->can(ApprovalChainSeeder::PERM_MANAGE),
        ]);
    }

    public function update(Request $request, string $key): RedirectResponse
    {
        $chain = $this->chains->findByKey($key);

        if ($chain === null) {
            abort(404);
        }

        $data = $request->validate(ChainStepValidator::rules($this->chains));

        if ($refusal = ChainStepValidator::checkSteps($data['steps'])) {
            return back()->withErrors(['steps' => $refusal]);
        }

        $this->chains->replaceSteps($chain, $data['steps'], null, null);

        return back()->with('success', "The {$chain->name} chain now has ".count($data['steps']).' stage(s). Desks follow it immediately.');
    }
}
