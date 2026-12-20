<?php

namespace Modules\HRM\Models\Employee;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\HRM\Database\Factories\EmployeeSalaryFactory;

class EmployeeSalary extends Model
{
    use HasFactory;

    protected $guarded = [];

    // 'date:Y-m-d', not 'date': a date-only column serialised as a UTC timestamp (2026-07-01T00:00:00Z) reads as 2026-06-30 in Asia/Dhaka, and the edit form wrote that shifted day straight back on save - every round trip cost a day.
    protected $casts = ['effective_from' => 'date:Y-m-d', 'effective_to' => 'date:Y-m-d', 'is_current' => 'boolean', 'basic_salary' => 'decimal:2', 'gross_salary' => 'decimal:2', 'net_salary' => 'decimal:2'];

    protected static function newFactory()
    {
        return EmployeeSalaryFactory::new();
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id', 'employee_id');
    }
}
