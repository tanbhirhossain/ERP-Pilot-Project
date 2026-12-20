<?php

namespace Modules\HRM\Models\Employee;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;
use Modules\CORE\Models\User;
use Modules\HRM\Database\Factories\EmployeeFactory;
use Modules\HRM\Models\Attendance\AttendanceDaily;
use Modules\HRM\Models\Attendance\AttendanceLog;
use Modules\HRM\Models\Attendance\AttendancePair;
use Modules\HRM\Models\ClearanceTask;
use Modules\HRM\Models\Department;
use Modules\HRM\Models\Designation;
use Modules\HRM\Models\DeviceUser;
use Modules\HRM\Models\EmployeeAsset;
use Modules\HRM\Models\EmployeeChecklist;
use Modules\HRM\Models\Employee\EmployeeResignation;
use Modules\HRM\Models\EmployeeDocument;
use Modules\HRM\Models\EmployeeMovement;
use Modules\HRM\Models\EmployeeProbation;
use Modules\HRM\Models\Organization;
use Modules\HRM\Models\Roster\RosterDuty;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Employee extends Model
{
    use HasFactory, LogsActivity, SoftDeletes;

    protected $guarded = [];

    protected $appends = ['photo_url'];

    protected $casts = ['joining_date' => 'date', 'date_of_birth' => 'date', 'is_active' => 'boolean', 'joining_salary' => 'decimal:2'];

    protected static function newFactory()
    {
        return EmployeeFactory::new();
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function designation(): BelongsTo
    {
        return $this->belongsTo(Designation::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function profile(): HasOne
    {
        return $this->hasOne(EmployeeProfile::class, 'employee_id', 'employee_id');
    }

    public function salaries(): HasMany
    {
        return $this->hasMany(EmployeeSalary::class, 'employee_id', 'employee_id');
    }

    public function currentSalary(): HasOne
    {
        return $this->hasOne(EmployeeSalary::class, 'employee_id', 'employee_id')->where('is_current', true)->latestOfMany();
    }

    public function educations(): HasMany
    {
        return $this->hasMany(EmployeeEducation::class, 'employee_id', 'employee_id');
    }

    public function experiences(): HasMany
    {
        return $this->hasMany(EmployeeExperience::class, 'employee_id', 'employee_id');
    }

    public function skills(): HasMany
    {
        return $this->hasMany(EmployeeSkill::class, 'employee_id', 'employee_id');
    }

    public function policy(): HasOne
    {
        return $this->hasOne(EmployeePolicy::class, 'employee_id', 'employee_id');
    }

    public function supervisors(): HasMany
    {
        return $this->hasMany(EmployeeSupervisor::class, 'employee_id', 'employee_id');
    }

    public function rosterDuties(): HasMany
    {
        return $this->hasMany(RosterDuty::class, 'employee_id', 'employee_id');
    }

    public function attendanceLogs(): HasMany
    {
        return $this->hasMany(AttendanceLog::class, 'employee_id', 'employee_id');
    }

    public function attendancePairs(): HasMany
    {
        return $this->hasMany(AttendancePair::class, 'employee_id', 'employee_id');
    }

    public function attendanceDailies(): HasMany
    {
        return $this->hasMany(AttendanceDaily::class, 'employee_id', 'employee_id');
    }

    public function deviceUsers(): HasMany
    {
        return $this->hasMany(DeviceUser::class, 'employee_id', 'employee_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class, 'employee_id', 'employee_id');
    }

    public function assetAssignments(): HasMany
    {
        return $this->hasMany(EmployeeAsset::class, 'employee_id', 'employee_id');
    }

    public function activeAssets(): HasMany
    {
        return $this->hasMany(EmployeeAsset::class, 'employee_id', 'employee_id')->whereNull('returned_date');
    }

    public function probations(): HasMany
    {
        return $this->hasMany(EmployeeProbation::class, 'employee_id', 'employee_id');
    }

    public function activeProbation(): HasMany
    {
        return $this->hasMany(EmployeeProbation::class, 'employee_id', 'employee_id')->whereIn('status', ['Active', 'Extended']);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(EmployeeMovement::class, 'employee_id', 'employee_id');
    }

    public function checklists(): HasMany
    {
        return $this->hasMany(EmployeeChecklist::class, 'employee_id', 'employee_id');
    }

    public function clearanceTasks(): HasMany
    {
        return $this->hasMany(ClearanceTask::class, 'employee_id', 'employee_id');
    }

    /**
     * Has this person's employment ended on or before `$date`?
     *
     * `employees.status` is a *label* — HR writes "Resigned" the day a resignation is agreed, which
     * can be three months before the last working day. Payroll must not read that label as "gone", or
     * it stops paying somebody who is still working their notice. So the question payroll actually
     * asks is this one: look at the approved resignation's date, and fall back to the label only for
     * leavers whose record predates the resignation table.
     *
     * Deliberately *not* a query scope: it needs the resignation, which is one small eager load, and
     * hiding it behind a scope made every caller that already held the employee re-query for it.
     */
    public function hasLeftOnOrBefore(?string $date = null): bool
    {
        if ($this->relationLoaded('resignations')) {
            $resignation = $this->resignations
                ->where('status', 'Approved')
                ->sortByDesc(fn ($row) => $row->last_working_date?->toDateString() ?? '')
                ->first();
        } else {
            $resignation = $this->resignations()->where('status', 'Approved')->orderByDesc('last_working_date')->first();
        }

        $lastDay = $resignation?->last_working_date;

        if ($lastDay !== null) {
            return $lastDay->toDateString() <= ($date ?? now()->toDateString());
        }

        // No resignation on record: the label is all there is, and it is only ever set by hand.
        return in_array((string) $this->status, ['Resigned', 'Terminated'], true);
    }

    /** The same question from the other side, and the one a salary period asks. */
    public function isStillEmployedOn(string $periodEnd): bool
    {
        return ! $this->hasLeftOnOrBefore($periodEnd);
    }

    /** Approved resignations only, newest last working day first — what `hasLeftOnOrBefore()` reads. */
    public function resignations(): HasMany
    {
        return $this->hasMany(EmployeeResignation::class, 'employee_id', 'employee_id');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('hrm_employee')->logAll()->logOnlyDirty()->setDescriptionForEvent(fn (string $event): string => class_basename($this).' '.$event);
    }

    /** Public URL of the uploaded photo for Inertia pages; null keeps the initials fallback. */
    public function getPhotoUrlAttribute(): ?string
    {
        if (! $this->photo) {
            return null;
        }

        return Storage::disk('public')->exists($this->photo) ? Storage::disk('public')->url($this->photo) : null;
    }
}
