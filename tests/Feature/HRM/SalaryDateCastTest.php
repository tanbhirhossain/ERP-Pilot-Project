<?php

use Illuminate\Support\Carbon;
use Modules\HRM\Models\Employee\EmployeeSalary;

it('serialises salary date columns as plain dates, not UTC timestamps', function () {
    // A date-only column cast as 'date' leaves the model as 2026-07-01T00:00:00Z.
    // The UI reads that in Asia/Dhaka and renders 2026-06-30, then posts the shifted
    // day straight back on save - each round trip walks the effective date a day back.
    $salary = new EmployeeSalary([
        'employee_id' => 'EMP-TEST',
        'effective_from' => '2026-07-01',
        'effective_to' => '2026-12-31',
    ]);

    $payload = $salary->toArray();

    expect($payload['effective_from'])->toBe('2026-07-01');
    expect($payload['effective_to'])->toBe('2026-12-31');
});

it('round-trips the effective date through a save and reload', function () {
    $salary = new EmployeeSalary(['employee_id' => 'EMP-TEST', 'effective_from' => '2026-07-01']);
    $salary->effective_to = null;

    // Simulate what the edit form does: read the serialised value, post it back.
    $fromForm = $salary->toArray()['effective_from'];
    $salary->effective_from = $fromForm;

    expect($salary->effective_from->toDateString())->toBe('2026-07-01');
});

it('keeps the date stable when the app timezone is ahead of UTC', function () {
    $previous = date_default_timezone_get();
    date_default_timezone_set('Asia/Dhaka');
    try {
        $salary = new EmployeeSalary(['employee_id' => 'EMP-TEST', 'effective_from' => '2026-07-01']);
        expect($salary->toArray()['effective_from'])->toBe('2026-07-01');
    } finally {
        date_default_timezone_set($previous);
    }
});
