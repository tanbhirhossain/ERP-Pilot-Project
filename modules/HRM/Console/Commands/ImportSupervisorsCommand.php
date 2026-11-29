<?php

namespace Modules\HRM\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\HRM\Models\Employee\Employee;
use Modules\HRM\Models\Employee\EmployeeSupervisor;
use PhpOffice\PhpSpreadsheet\IOFactory;

class ImportSupervisorsCommand extends Command
{
    protected $signature = 'hrm:import-supervisors
        {file : Path to the HR-filled Supervisor Mapping workbook (.xlsx or .csv)}
        {--dry : Validate everything but write nothing}';

    protected $description = 'Import employee-to-supervisor mappings (org chart) from the HR-filled template';

    private const TYPES = ['Supervisor', 'Manager', 'Incharge', 'Reporting Manager', 'Department Head'];

    public function handle(): int
    {
        $file = (string) $this->argument('file');
        if (! is_file($file)) {
            $this->error("File not found: {$file}");

            return Command::FAILURE;
        }

        try {
            $book = IOFactory::load($file);
        } catch (\Throwable $e) {
            $this->error('Could not read workbook: '.$e->getMessage());

            return Command::FAILURE;
        }

        $sheet = $book->getSheetByName('Mapping') ?? $book->getSheet(0);
        $grid = $sheet->toArray(null, true, true, false);

        $headerAt = null;
        $cols = [];
        foreach ($grid as $i => $row) {
            $norm = array_map(fn ($c): string => strtolower(trim((string) $c)), $row);
            if (in_array('employee_id', $norm, true)) {
                $headerAt = $i;
                foreach (['employee_id', 'supervisor_employee_id', 'supervisor_type', 'is_primary'] as $key) {
                    $cols[$key] = array_search($key, $norm, true);
                }
                break;
            }
        }
        if ($headerAt === null || $cols['employee_id'] === false || $cols['supervisor_employee_id'] === false) {
            $this->error('No header row with employee_id + supervisor_employee_id found. Use the official template.');

            return Command::FAILURE;
        }

        $staff = Employee::query()->pluck('user_id', 'employee_id');
        $grouped = [];
        $errors = [];
        $warnings = [];
        $topBosses = 0;

        foreach (array_slice($grid, $headerAt + 1) as $offset => $row) {
            $line = $headerAt + $offset + 2; // 1-based sheet row
            $emp = trim((string) ($row[$cols['employee_id']] ?? ''));
            $sup = trim((string) ($row[$cols['supervisor_employee_id']] ?? ''));
            if ($emp === '' && $sup === '') {
                continue;
            }
            if ($emp === '') {
                $errors[] = "row {$line}: supervisor '{$sup}' with no employee_id";

                continue;
            }
            if (! $staff->has($emp)) {
                $errors[] = "row {$line}: unknown employee_id '{$emp}'";

                continue;
            }
            if ($sup === '') {
                $topBosses++; // top of a chain: nobody to report to
                continue;
            }
            if (! $staff->has($sup)) {
                $errors[] = "row {$line}: {$emp} reports to unknown employee_id '{$sup}'";

                continue;
            }
            if ($sup === $emp) {
                $errors[] = "row {$line}: {$emp} cannot supervise themselves";

                continue;
            }

            $type = $cols['supervisor_type'] === false ? null : trim((string) ($row[$cols['supervisor_type']] ?? ''));
            if ($type === '') {
                $type = null;
            }
            if ($type !== null && ! in_array($type, self::TYPES, true)) {
                $errors[] = "row {$line}: {$emp} has invalid supervisor_type '{$type}'";

                continue;
            }

            $rawPrimary = $cols['is_primary'] === false ? '' : strtolower(trim((string) ($row[$cols['is_primary']] ?? '')));
            $primary = ! in_array($rawPrimary, ['false', '0', 'no', 'n'], true);

            $supUserId = $staff[$sup] ? (int) $staff[$sup] : null;
            if ($supUserId === null) {
                $warnings[] = "{$emp} reports to {$sup}, who has no login — kept as chart-only, approvals still fall back to the desk";
            }

            $grouped[$emp][] = [
                'employee_id' => $emp,
                'supervisor_id' => $supUserId,
                'supervisor_employee_id' => $sup,
                'supervisor_type' => $type,
                'is_active' => true,
                'is_primary' => $primary,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        foreach ($grouped as $emp => $mappings) {
            $primaries = count(array_filter($mappings, fn ($m): bool => $m['is_primary']));
            if ($primaries > 1) {
                // First TRUE wins; the rest become secondary lines. Deterministic, no silent dupes.
                $kept = false;
                foreach ($mappings as $i => $m) {
                    if ($m['is_primary'] && $kept) {
                        $grouped[$emp][$i]['is_primary'] = false;
                    } elseif ($m['is_primary']) {
                        $kept = true;
                    }
                }
                $warnings[] = "{$emp} listed {$primaries} primary lines — kept the first, demoted the rest";
            }
        }

        $dry = (bool) $this->option('dry');
        if (! $dry && $grouped !== []) {
            DB::transaction(function () use ($grouped): void {
                EmployeeSupervisor::whereIn('employee_id', array_keys($grouped))->delete();
                foreach ($grouped as $mappings) {
                    EmployeeSupervisor::insert($mappings);
                }
            });
        }

        $imported = array_sum(array_map(fn (array $m): int => count($m), $grouped));
        $this->table(
            ['Measure', 'Count'],
            [
                ['Employees mapped', count($grouped)],
                ['Mapping rows '.($dry ? '(would import)' : 'imported'), $imported],
                ['Top bosses (left empty)', $topBosses],
                ['Warnings', count($warnings)],
                ['Errors', count($errors)],
            ]
        );
        foreach ($warnings as $w) {
            $this->warn($w);
        }
        foreach ($errors as $e) {
            $this->error($e);
        }
        if ($dry) {
            $this->info('Dry run — nothing was written.');
        }

        return $errors === [] ? Command::SUCCESS : Command::FAILURE;
    }
}
