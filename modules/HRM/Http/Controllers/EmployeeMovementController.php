<?php

namespace Modules\HRM\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\CORE\Support\PaginatedResource;
use Modules\HRM\Models\Department;
use Modules\HRM\Models\Designation;
use Modules\HRM\Models\EmployeeMovement;
use Modules\HRM\Services\MovementService;

/**
 * Career movements — transfers, promotions, demotions and grade changes.
 *
 * Approval is the consequential step: MovementService::approve() writes through
 * to the employee master and appends a salary-history row, so it is gated by
 * `hrm.movements.approve` rather than the plain manage permission.
 */
class EmployeeMovementController extends Controller
{
    public function __construct(private readonly MovementService $svc) {}

    /**
     * Columns the register may be sorted by (SQA-OBS-MOVEMENTS: the index had no search box and no
     * sortable column at all). An unknown key degrades to newest-effective-first (SQA-036).
     */
    private const INDEX_SORTS = ['movement_no', 'employee_id', 'movement_type', 'effective_date', 'status'];

    public function index(Request $r): Response
    {
        $q = EmployeeMovement::query()
            ->with([
                'employee:id,employee_id,full_name',
                'fromDepartment:id,name',
                'toDepartment:id,name',
                'fromDesignation:id,name',
                'toDesignation:id,name',
            ]);

        if ($status = $r->input('filters.status', $r->input('status'))) {
            $q->where('status', $status);
        }
        if ($type = $r->input('filters.movement_type', $r->input('movement_type'))) {
            $q->where('movement_type', $type);
        }
        if ($employeeId = $r->input('filters.employee_id', $r->input('employee_id'))) {
            $q->where('employee_id', $employeeId);
        }

        $search = trim((string) $r->input('search', ''));
        if ($search !== '') {
            $needle = '%'.addcslashes($search, '%_').'%';
            $q->where(function ($group) use ($needle): void {
                $group->where('movement_no', 'like', $needle)
                    ->orWhere('employee_id', 'like', $needle)
                    ->orWhereHas('employee', fn ($e) => $e->where('full_name', 'like', $needle));
            });
        }

        $sort = $r->input('sort');
        $sort = is_string($sort) && in_array($sort, self::INDEX_SORTS, true) ? $sort : null;
        $dir = strtolower((string) $r->input('dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        if ($sort !== null) {
            $q->orderBy($sort, $dir);
        }
        $q->latest('effective_date')->latest('id');

        return Inertia::render('HRM::Movements/Index', [
            'movements' => PaginatedResource::from(
                $q->paginate(min(100, max(1, $r->integer('per_page', 20))))->withQueryString()->through(fn (EmployeeMovement $m) => [
                    'id' => $m->id,
                    'movement_no' => $m->movement_no,
                    'employee_id' => $m->employee_id,
                    'employee' => $m->employee ? ['id' => $m->employee->id, 'employee_id' => $m->employee->employee_id, 'full_name' => $m->employee->full_name] : null,
                    'movement_type' => $m->movement_type,
                    'effective_date' => $m->effective_date,
                    'from_department_id' => $m->from_department_id,
                    'to_department_id' => $m->to_department_id,
                    'from_designation_id' => $m->from_designation_id,
                    'to_designation_id' => $m->to_designation_id,
                    'from_department' => $m->fromDepartment ? ['name' => $m->fromDepartment->name] : null,
                    'to_department' => $m->toDepartment ? ['name' => $m->toDepartment->name] : null,
                    'from_designation' => $m->fromDesignation ? ['name' => $m->fromDesignation->name] : null,
                    'to_designation' => $m->toDesignation ? ['name' => $m->toDesignation->name] : null,
                    'increment_amount' => $m->increment_amount,
                    'status' => $m->status,
                ]),
            ),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('HRM::Movements/Create', [
            'departments' => Department::query()->orderBy('name')->get(['id', 'name', 'code']),
            'designations' => Designation::query()->orderBy('name')->get(['id', 'name', 'grade']),
        ]);
    }

    public function store(Request $r): RedirectResponse
    {
        $data = $r->validate([
            'employee_id' => ['required', 'string', 'exists:employees,employee_id'],
            'movement_type' => ['required', 'in:Transfer,Promotion,Demotion,Department Change,Designation Change,Grade Change,Location Transfer'],
            'effective_date' => ['required', 'date'],
            'to_department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'to_designation_id' => ['nullable', 'integer', 'exists:designations,id'],
            'from_grade' => ['nullable', 'string', 'max:50'],
            'to_grade' => ['nullable', 'string', 'max:50'],
            'to_salary' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $movement = $this->svc->create($data['employee_id'], $data);

        return redirect()
            ->route('hrm.movements.show', $movement->id)
            ->with('success', "Movement {$movement->movement_no} created as draft.");
    }

    public function show(EmployeeMovement $movement): Response
    {
        $movement->load([
            'employee:id,employee_id,full_name',
            'fromDepartment:id,name',
            'toDepartment:id,name',
            'fromDesignation:id,name',
            'toDesignation:id,name',
        ]);

        return Inertia::render('HRM::Movements/Show', ['movement' => $movement]);
    }

    public function submit(EmployeeMovement $movement): RedirectResponse
    {
        try {
            $this->svc->submit($movement);
        } catch (\DomainException $e) {
            return back()->withErrors(['movement' => $e->getMessage()]);
        }

        return back()->with('success', "Movement {$movement->movement_no} submitted for approval.");
    }

    public function approve(EmployeeMovement $movement): RedirectResponse
    {
        try {
            $approved = $this->svc->approve($movement);
        } catch (\DomainException $e) {
            return back()->withErrors(['movement' => $e->getMessage()]);
        }

        // SQA-OBS-MOVEMENTS: the toast claimed "employee master and salary history updated" even when
        // every "To" field was blank and approving the movement changed nothing. Say what actually
        // moved, and say so plainly when nothing did.
        $changed = [];
        if ($approved && (int) $approved->to_department_id !== (int) $approved->from_department_id) {
            $changed[] = 'department';
        }
        if ($approved && (int) $approved->to_designation_id !== (int) $approved->from_designation_id) {
            $changed[] = 'designation';
        }
        if ($approved && abs((float) $approved->to_salary - (float) $approved->from_salary) > 0.009) {
            $changed[] = 'salary';
        }

        $message = $changed === []
            ? "Movement {$movement->movement_no} approved - nothing on the movement differs from the employee's current record, so no field was changed."
            : "Movement {$movement->movement_no} approved - updated: ".implode(', ', $changed).'.';

        return back()->with('success', $message);
    }

    public function reject(Request $r, EmployeeMovement $movement): RedirectResponse
    {
        $data = $r->validate(['reason' => ['required', 'string', 'min:10', 'max:1000']]);

        try {
            $this->svc->reject($movement, $data['reason']);
        } catch (\DomainException $e) {
            return back()->withErrors(['movement' => $e->getMessage()]);
        }

        return back()->with('success', "Movement {$movement->movement_no} rejected.");
    }

    public function cancel(EmployeeMovement $movement): RedirectResponse
    {
        try {
            $this->svc->cancel($movement);
        } catch (\DomainException $e) {
            return back()->withErrors(['movement' => $e->getMessage()]);
        }

        return back()->with('success', "Movement {$movement->movement_no} cancelled.");
    }
}
