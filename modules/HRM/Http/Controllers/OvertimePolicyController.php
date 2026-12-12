<?php

namespace Modules\HRM\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\HRM\Models\OvertimePolicy;
use Modules\HRM\Services\OvertimePolicyService;

class OvertimePolicyController extends Controller
{
    public function index(Request $r): Response
    {
        return Inertia::render('HRM::OvertimePolicies/Index', [
            'policies' => OvertimePolicy::latest()->paginate(20)->withQueryString(),
        ]);
    }

    public function store(Request $r)
    {
        $data = $r->validate([
            'name' => ['required', 'string', 'max:120'],
            'employment_type' => ['nullable', 'string', 'max:50'],
            'max_ot_hours_daily' => ['required', 'numeric', 'min:0', 'max:24'],
            'max_ot_hours_monthly' => ['required', 'numeric', 'min:0', 'max:500'],
            'ot_rate_multiplier' => ['required', 'numeric', 'min:0', 'max:10'],
            'holiday_ot_rate' => ['required', 'numeric', 'min:0', 'max:10'],
            'extra_duty_rate' => ['required', 'numeric', 'min:0', 'max:10'],
            'requires_approval' => ['boolean'],
            'approval_levels' => ['nullable', 'integer', 'min:1', 'max:10'],
            'is_active' => ['boolean'],
        ]);
        OvertimePolicy::create($data);

        return back()->with('success', 'OT policy saved.');
    }

    public function toggle(OvertimePolicy $overtimePolicy)
    {
        $overtimePolicy->update(['is_active' => ! $overtimePolicy->is_active]);

        return back()->with('success', 'Toggled.');
    }

    public function seed()
    {
        app(OvertimePolicyService::class)->seedDefault();

        return back()->with('success', 'Seeded default OT policy: 3h daily, 36h monthly, 1x/2x rates.');
    }
}
