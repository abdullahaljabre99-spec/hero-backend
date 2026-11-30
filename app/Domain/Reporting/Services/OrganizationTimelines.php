<?php

namespace App\Domain\Reporting\Services;

use Illuminate\Support\Facades\DB;

/**
 * Set-based version of EmployeeOrganizationAsOfService (Phase 12) for reports:
 * one history query for many employees instead of one per employee/date. The
 * replay rule is identical — start from the organization BEFORE the earliest
 * recorded change, then apply every change effective on or before the date —
 * and an employee with no history falls back to the current snapshot. The
 * equivalence is asserted by a test.
 */
class OrganizationTimelines
{
    public const FIELDS = ['branch_id', 'department_id', 'section_id', 'unit_id', 'job_id', 'manager_id'];

    /** @var array<int, array{initial: array<string, ?int>, changes: list<array{0: string, 1: array<string, ?int>}>}> */
    private array $timelines = [];

    /**
     * @param  list<int>  $employeeIds
     */
    public function load(int $companyId, array $employeeIds): void
    {
        $need = array_values(array_diff(array_unique($employeeIds), array_keys($this->timelines)));

        foreach (array_chunk($need, 400) as $chunk) {
            $snapshots = DB::table('employees')
                ->where('company_id', $companyId)
                ->whereIn('id', $chunk)
                ->get(array_merge(['id'], self::FIELDS))
                ->keyBy('id');

            $histories = DB::table('employee_organization_histories')
                ->where('company_id', $companyId)
                ->whereIn('employee_id', $chunk)
                ->orderBy('effective_date')
                ->orderBy('id')
                ->get()
                ->groupBy('employee_id');

            foreach ($chunk as $id) {
                $rows = $histories->get($id);

                if ($rows === null || $rows->isEmpty()) {
                    $snap = $snapshots->get($id);
                    $state = [];
                    foreach (self::FIELDS as $f) {
                        $state[$f] = $snap !== null && $snap->{$f} !== null ? (int) $snap->{$f} : null;
                    }
                    $this->timelines[$id] = ['initial' => $state, 'changes' => []];

                    continue;
                }

                $initial = [];
                foreach (self::FIELDS as $f) {
                    $v = $rows->first()->{'previous_'.$f};
                    $initial[$f] = $v !== null ? (int) $v : null;
                }

                $changes = [];
                foreach ($rows as $row) {
                    $state = [];
                    foreach (self::FIELDS as $f) {
                        $v = $row->{'new_'.$f};
                        $state[$f] = $v !== null ? (int) $v : null;
                    }
                    $changes[] = [substr((string) $row->effective_date, 0, 10), $state];
                }

                $this->timelines[$id] = ['initial' => $initial, 'changes' => $changes];
            }
        }
    }

    /**
     * @return array<string, ?int>
     */
    public function at(int $employeeId, string $date): array
    {
        $timeline = $this->timelines[$employeeId] ?? null;

        if ($timeline === null) {
            return array_fill_keys(self::FIELDS, null);
        }

        $state = $timeline['initial'];

        foreach ($timeline['changes'] as [$effective, $new]) {
            if ($effective > $date) {
                break;
            }
            $state = $new;
        }

        return $state;
    }
}
