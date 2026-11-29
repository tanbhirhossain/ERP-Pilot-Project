<?php

namespace Modules\HRM\Support\Api;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\HRM\Models\Attendance\AttendanceDaily;

/**
 * Machine-recorded context for overtime / extra-duty rows, in one query.
 *
 * An approver deciding blind on claimed hours is how ghost overtime gets paid:
 * every OT/ED payload (mobile desk, team list, self-service) must carry the
 * attendance source next to the claim — the eligible portion, the worked total,
 * and the day's status. The daily link is made on date() because duty_date is
 * stored in both 'Y-m-d' and 'Y-m-d 00:00:00' shapes.
 */
class OvertimeSource
{
    /** @var array<string, AttendanceDaily> keyed by "EMP|Y-m-d" */
    private array $map = [];

    /**
     * @param iterable<array{employee_id: string, date: string}> $pairs
     */
    public static function forPairs(iterable $pairs): self
    {
        $codes = [];
        $dates = [];

        foreach ($pairs as $pair) {
            $codes[] = $pair['employee_id'];
            $dates[] = $pair['date'];
        }

        $self = new self();

        if ($codes === [] || $dates === []) {
            return $self;
        }

        $dailies = AttendanceDaily::query()
            ->whereIn('employee_id', array_values(array_unique($codes)))
            ->whereIn(DB::raw('date(duty_date)'), array_values(array_unique($dates)))
            ->get(['employee_id', 'duty_date', 'total_overtime_hours', 'grand_total_hours', 'status']);

        foreach ($dailies as $daily) {
            $self->map[$daily->employee_id.'|'.self::dateKey($daily->duty_date)] = $daily;
        }

        return $self;
    }

    /**
     * @param iterable<\Modules\HRM\Models\Roster\RosterOvertime> $rows
     */
    public static function forRows(iterable $rows): self
    {
        $pairs = [];

        foreach ($rows as $row) {
            $pairs[] = ['employee_id' => $row->employee_id, 'date' => self::dateKey($row->overtime_date)];
        }

        return self::forPairs($pairs);
    }

    /**
     * Stamp source fields onto Eloquent rows so they serialize with the payload.
     *
     * @param iterable<\Modules\HRM\Models\Roster\RosterOvertime> $rows
     */
    public function attachToModels(iterable $rows): void
    {
        foreach ($rows as $row) {
            $date = self::dateKey($row->overtime_date);
            $row->setAttribute('source_hours', $this->sourceHours($row->employee_id, $date, (string) $row->overtime_type));
            $row->setAttribute('worked_hours', $this->workedHours($row->employee_id, $date));
            $row->setAttribute('attendance_status', $this->status($row->employee_id, $date));
        }
    }

    /** Eligible portion for the row's kind: OT excess for Overtime, whole day for Extra/Holiday Duty. */
    public function sourceHours(string $code, string $date, string $type): float
    {
        $daily = $this->map[$code.'|'.$date] ?? null;

        if ($daily === null) {
            return 0.0;
        }

        return (float) ($type === 'Overtime' ? $daily->total_overtime_hours : $daily->grand_total_hours);
    }

    public function workedHours(string $code, string $date): float
    {
        // Note: `$this->map[$k]?->x` still throws on a missing key — nullsafe guards
        // null, not undefined keys — so the lookup is coalesced first.
        $daily = $this->map[$code.'|'.$date] ?? null;

        return (float) ($daily?->grand_total_hours ?? 0);
    }

    public function status(string $code, string $date): ?string
    {
        return ($this->map[$code.'|'.$date] ?? null)?->status;
    }

    public static function dateKey(mixed $value): string
    {
        if ($value instanceof Carbon) {
            return $value->toDateString();
        }

        return substr((string) $value, 0, 10);
    }
}
