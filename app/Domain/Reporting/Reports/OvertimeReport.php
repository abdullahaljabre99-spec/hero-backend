<?php

namespace App\Domain\Reporting\Reports;

use App\Application\DTOs\Reporting\EmployeeScope;
use App\Application\DTOs\Reporting\ReportFilters;
use Illuminate\Support\Facades\DB;

/**
 * Persisted Phase 8 overtime results dated within the period. Minutes only
 * (no monetary value is derived). approved_minutes is null until HR decides;
 * null is summed as 0. `status` filters overtime_results.status.
 */
class OvertimeReport extends BaseReport
{
    public function key(): string
    {
        return 'overtime';
    }

    public function extraPermissions(): array
    {
        return ['overtime.results.view'];
    }

    public function groupColumns(): array
    {
        return ['status'];
    }

    public function metrics(): array
    {
        return ['results' => 'int', 'expected_minutes' => 'int', 'actual_minutes' => 'int', 'approved_minutes' => 'int'];
    }

    public function facts(int $companyId, ReportFilters $filters, EmployeeScope $scope): iterable
    {
        $q = DB::table('overtime_results')
            ->where('company_id', $companyId)
            ->whereIn('employee_id', $this->visibleEmployees($companyId, $filters, $scope))
            ->select('employee_id', 'date', 'status', 'expected_minutes', 'actual_minutes', 'approved_minutes');
        $this->inPeriod($q, 'date', $filters);

        if ($filters->status !== null) {
            $q->where('status', $filters->status);
        }

        foreach ($q->orderBy('id')->cursor() as $r) {
            yield [
                'employee_id' => (int) $r->employee_id,
                'date' => substr((string) $r->date, 0, 10),
                'group' => ['status' => (string) $r->status],
                'metrics' => [
                    'results' => 1,
                    'expected_minutes' => (int) $r->expected_minutes,
                    'actual_minutes' => (int) ($r->actual_minutes ?? 0),
                    'approved_minutes' => (int) ($r->approved_minutes ?? 0),
                ],
            ];
        }
    }
}
