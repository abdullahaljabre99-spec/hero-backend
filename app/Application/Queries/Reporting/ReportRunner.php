<?php

namespace App\Application\Queries\Reporting;

use App\Application\DTOs\Reporting\EmployeeScope;
use App\Application\DTOs\Reporting\ReportFilters;
use App\Application\DTOs\Reporting\ReportResult;
use App\Domain\Reporting\Reports\ReportDefinition;
use App\Domain\Reporting\Services\OrganizationTimelines;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Shared, read-only report engine.
 *
 * 1. The report yields facts for visible employees only (company + data scope
 *    are already in its query).
 * 2. Each fact is assigned the employee's organization AS OF the fact's date
 *    (OrganizationTimelines) and dropped if it fails a branch/department/
 *    section/job filter. A fact therefore appears at most once, under exactly
 *    one organization — joins cannot duplicate it.
 * 3. Facts are summed per (employee, organization, group columns). Money uses
 *    bcmath at scale 2; amounts of different groups (e.g. currencies) are
 *    never added together.
 */
class ReportRunner
{
    public const MAX_ROWS = 50000;

    public const MAX_PERIOD_DAYS = 366;

    private const BATCH = 1000;

    public function run(ReportDefinition $report, int $companyId, ReportFilters $filters, EmployeeScope $scope): ReportResult
    {
        $timelines = new OrganizationTimelines;
        $groups = $report->groupColumns();
        $metrics = $report->metrics();
        $acc = [];

        $flush = function (array $batch) use (&$acc, $timelines, $companyId, $filters, $groups, $metrics): void {
            $timelines->load($companyId, array_column($batch, 'employee_id'));

            foreach ($batch as $fact) {
                $org = $timelines->at($fact['employee_id'], $fact['date']);

                if (($filters->branchId !== null && $org['branch_id'] !== $filters->branchId)
                    || ($filters->departmentId !== null && $org['department_id'] !== $filters->departmentId)
                    || ($filters->sectionId !== null && $org['section_id'] !== $filters->sectionId)
                    || ($filters->jobId !== null && $org['job_id'] !== $filters->jobId)) {
                    continue;
                }

                $groupValues = [];
                foreach ($groups as $g) {
                    $groupValues[$g] = $fact['group'][$g] ?? '';
                }

                $key = json_encode([$fact['employee_id'], $org['branch_id'], $org['department_id'], $org['section_id'], $org['job_id'], $groupValues]);

                if (! isset($acc[$key])) {
                    if (count($acc) >= self::MAX_ROWS) {
                        throw ValidationException::withMessages([
                            'report' => ['The report is too large. Narrow the period or add filters.'],
                        ]);
                    }
                    $acc[$key] = [
                        'employee_id' => $fact['employee_id'],
                        'branch_id' => $org['branch_id'],
                        'department_id' => $org['department_id'],
                        'section_id' => $org['section_id'],
                        'job_id' => $org['job_id'],
                        'group' => $groupValues,
                        'records' => 0,
                        'metrics' => array_map(fn ($t) => $t === 'money' ? '0.00' : 0, $metrics),
                    ];
                }

                $acc[$key]['records']++;
                foreach ($metrics as $name => $type) {
                    $v = $fact['metrics'][$name] ?? ($type === 'money' ? '0.00' : 0);
                    $acc[$key]['metrics'][$name] = $type === 'money'
                        ? bcadd($acc[$key]['metrics'][$name], (string) $v, 2)
                        : $acc[$key]['metrics'][$name] + (int) $v;
                }
            }
        };

        $batch = [];
        foreach ($report->facts($companyId, $filters, $scope) as $fact) {
            $batch[] = $fact;
            if (count($batch) >= self::BATCH) {
                $flush($batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            $flush($batch);
        }

        return $this->shape($report, $companyId, array_values($acc));
    }

    /**
     * @param  list<array<string, mixed>>  $acc
     */
    private function shape(ReportDefinition $report, int $companyId, array $acc): ReportResult
    {
        $groups = $report->groupColumns();
        $metrics = $report->metrics();

        $employees = $this->lookup('employees', $companyId, array_column($acc, 'employee_id'), ['id', 'employee_number', 'first_name', 'last_name']);
        $names = [
            'branch' => $this->lookup('branches', $companyId, array_column($acc, 'branch_id'), ['id', 'name']),
            'department' => $this->lookup('departments', $companyId, array_column($acc, 'department_id'), ['id', 'name']),
            'section' => $this->lookup('sections', $companyId, array_column($acc, 'section_id'), ['id', 'name']),
            'job' => $this->lookup('job_titles', $companyId, array_column($acc, 'job_id'), ['id', 'title']),
        ];

        $rows = [];
        foreach ($acc as $a) {
            $e = $employees[$a['employee_id']] ?? null;
            $row = [
                'employee_id' => $a['employee_id'],
                'employee_number' => $e?->employee_number,
                'employee_name' => $e !== null ? trim($e->first_name.' '.$e->last_name) : null,
            ];
            foreach (['branch' => 'name', 'department' => 'name', 'section' => 'name', 'job' => 'title'] as $dim => $col) {
                $id = $a[$dim.'_id'];
                $row[$dim.'_id'] = $id;
                $row[$dim] = $id !== null ? ($names[$dim][$id]->{$col} ?? null) : null;
            }
            foreach ($groups as $g) {
                $row[$g] = $a['group'][$g];
            }
            $row['records'] = $a['records'];
            foreach ($metrics as $name => $_) {
                $row[$name] = $a['metrics'][$name];
            }
            $rows[] = $row;
        }

        usort($rows, fn ($x, $y) => [$x['employee_number'], $x['employee_id'], $x['branch_id'], $x['department_id'], $x['section_id'], $x['job_id'], implode('|', array_map(fn ($g) => (string) $x[$g], $groups))]
            <=> [$y['employee_number'], $y['employee_id'], $y['branch_id'], $y['department_id'], $y['section_id'], $y['job_id'], implode('|', array_map(fn ($g) => (string) $y[$g], $groups))]);

        $columns = array_merge(
            ['employee_id', 'employee_number', 'employee_name', 'branch_id', 'branch', 'department_id', 'department', 'section_id', 'section', 'job_id', 'job'],
            $groups, ['records'], array_keys($metrics),
        );

        return new ReportResult($report->key(), $columns, $rows, $this->totals($rows, $groups, $metrics));
    }

    /**
     * Totals per group-column combination (never across currencies/statuses).
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function totals(array $rows, array $groups, array $metrics): array
    {
        $totals = [];
        foreach ($rows as $row) {
            $key = json_encode(array_map(fn ($g) => $row[$g], $groups));
            if (! isset($totals[$key])) {
                $totals[$key] = array_merge(
                    array_combine($groups, array_map(fn ($g) => $row[$g], $groups)) ?: [],
                    ['employees' => [], 'records' => 0],
                    array_map(fn ($t) => $t === 'money' ? '0.00' : 0, $metrics),
                );
            }
            $totals[$key]['employees'][$row['employee_id']] = true;
            $totals[$key]['records'] += $row['records'];
            foreach ($metrics as $name => $type) {
                $totals[$key][$name] = $type === 'money'
                    ? bcadd($totals[$key][$name], (string) $row[$name], 2)
                    : $totals[$key][$name] + (int) $row[$name];
            }
        }

        $out = [];
        foreach ($totals as $t) {
            $t['employees'] = count($t['employees']);
            $out[] = $t;
        }

        return $out;
    }

    /**
     * @param  list<?int>  $ids
     * @param  list<string>  $columns
     * @return array<int, object>
     */
    private function lookup(string $table, int $companyId, array $ids, array $columns): array
    {
        $ids = array_values(array_unique(array_filter($ids, fn ($i) => $i !== null)));
        $found = [];

        foreach (array_chunk($ids, 400) as $chunk) {
            foreach (DB::table($table)->where('company_id', $companyId)->whereIn('id', $chunk)->get($columns) as $r) {
                $found[(int) $r->id] = $r;
            }
        }

        return $found;
    }
}
