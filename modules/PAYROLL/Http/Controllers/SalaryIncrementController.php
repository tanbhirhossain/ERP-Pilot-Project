<?php

namespace Modules\PAYROLL\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\CORE\Support\PaginatedResource;
use Modules\PAYROLL\Interfaces\HRM\EmployeePayrollDataProviderInterface;
use Modules\PAYROLL\Models\SalaryIncrement;
use Modules\PAYROLL\Services\SalaryIncrementService;

final class SalaryIncrementController extends Controller
{
    public function index(Request $request, SalaryIncrementService $increments): Response
    {
        $status = $request->input('filters.status');
        if (! is_string($status) || ! in_array($status, ['pending', 'approved', 'applied', 'rejected'], true)) {
            $status = null;
        }
        $search = $request->input('search');
        if (! is_string($search)) {
            $search = null;
        }

        // SQA-OBS-INCREMENTS: the register had no sortable column at all. The whitelist lives in
        // SalaryIncrementService::SORTABLE; an unknown key degrades to the default order (SQA-036).
        $sort = $request->input('sort');
        $sort = is_string($sort) && in_array($sort, SalaryIncrementService::SORTABLE, true) ? $sort : null;
        $dir = strtolower((string) $request->input('dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        return Inertia::render('PAYROLL::Increments/Index', [
            'canApprove' => $request->user()?->can('payroll.increments.approve') ?? false,
            'increments' => PaginatedResource::from(
                $increments->paginate($request->integer('per_page', 25), $search, $status, $sort, $dir)
                    ->through(fn (SalaryIncrement $row) => $row->toArray()),
            ),
        ]);
    }

    public function create(EmployeePayrollDataProviderInterface $employees, SalaryIncrementService $increments): Response
    {
        // SQA-OBS-INCREMENTS: "All active employees" was one click with no idea how many people
        // that is. The number comes from the same resolver the store action uses, so the warning
        // and the write can never disagree. The screen re-asks through eligibleCount() whenever
        // the effective date changes, because the eligible set is decided by that date.
        return Inertia::render('PAYROLL::Increments/Create', [
            'employeeOptions' => $employees->employeeOptions(null, 200),
            'allScopeCount' => count($increments->eligibleEmployeeIds('all', ['effective_date' => now()->toDateString()])),
        ]);
    }

    /** How many employees an "all" increment would target on a given effective date. */
    public function eligibleCount(Request $request, SalaryIncrementService $increments): JsonResponse
    {
        $effectiveDate = $request->input('effective_date');
        $effectiveDate = is_string($effectiveDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $effectiveDate)
            ? $effectiveDate
            : now()->toDateString();

        return response()->json([
            'count' => count($increments->eligibleEmployeeIds('all', ['effective_date' => $effectiveDate])),
        ]);
    }

    public function store(Request $request, SalaryIncrementService $increments): RedirectResponse
    {
        $data = $request->validate([
            'scope' => ['required', 'in:single,selected,all'],
            'employee_id' => ['exclude_unless:scope,single', 'required_if:scope,single', 'exists:employees,employee_id'],
            'employee_ids' => ['exclude_unless:scope,selected', 'required_if:scope,selected', 'array', 'min:1', 'max:2000'],
            'employee_ids.*' => ['required', 'distinct', 'exists:employees,employee_id'],
            'increment_type' => ['required', 'in:fixed,percentage'],
            'increment_value' => ['required', 'numeric', 'gt:0', 'max:9999999999.99'],
            'effective_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        if ($data['increment_type'] === 'percentage' && (float) $data['increment_value'] > 1000) {
            throw ValidationException::withMessages(['increment_value' => 'Percentage increases cannot exceed 1,000%.']);
        }

        $employeeIds = $increments->eligibleEmployeeIds($data['scope'], $data);
        if (! $employeeIds) {
            return back()->with('error', 'No payroll-eligible employees were found for this increment.');
        }

        $result = $increments->createForEmployees($data, $employeeIds, $request->user()?->id);
        if ($result['created']->isEmpty()) {
            $message = $result['duplicates'] > 0
                ? 'No requests were created: a pending or applied increment already exists for the selected employee/date.'
                : 'No requests were created because the selected employees have no eligible salary record on the effective date.';

            return back()->with('error', $message);
        }

        $message = $result['created']->count().' salary increment request(s) submitted for approval.';
        if ($result['skipped'] > 0) {
            $message .= ' '.$result['skipped'].' employee(s) skipped because no eligible effective salary record was found.';
        }
        if ($result['duplicates'] > 0) {
            $message .= ' '.$result['duplicates'].' duplicate employee/date request(s) skipped.';
        }

        return redirect()->route('payroll.increments.index')->with('success', $message);
    }

    public function approve(Request $request, SalaryIncrement $increment, SalaryIncrementService $increments): RedirectResponse
    {
        $data = $request->validate(['comments' => ['nullable', 'string', 'max:1000']]);
        $increments->approve($increment, (int) $request->user()->id, $data['comments'] ?? null);

        return back()->with('success', 'Increment approved and recorded in HRM salary history.');
    }

    public function reject(Request $request, SalaryIncrement $increment, SalaryIncrementService $increments): RedirectResponse
    {
        $data = $request->validate(['comments' => ['nullable', 'string', 'max:1000']]);
        $increments->reject($increment, (int) $request->user()->id, $data['comments'] ?? null);

        return back()->with('success', 'Increment request rejected with a decision audit record.');
    }
}
