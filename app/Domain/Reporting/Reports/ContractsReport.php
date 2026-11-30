<?php

namespace App\Domain\Reporting\Reports;

use App\Application\DTOs\Reporting\EmployeeScope;
use App\Application\DTOs\Reporting\ReportFilters;
use Illuminate\Support\Facades\DB;

/**
 * Contracts whose end_date falls in the period (contract expiry). Open-ended contracts are never listed. status filters contracts.status. Salary fields are deliberately not exposed.
 */
class ContractsReport extends BaseReport
{
    public function key(): string
    {
        return 'contracts';
    }

    public function extraPermissions(): array
    {
        return ['contracts.view'];
    }

    public function groupColumns(): array
    {
        return ['status'];
    }

    public function metrics(): array
    {
        return ['contracts' => 'int'];
    }

    public function facts(int $companyId, ReportFilters $filters, EmployeeScope $scope): iterable
    {
        $q = DB::table('contracts')
            ->where('company_id', $companyId)
            ->whereIn('employee_id', $this->visibleEmployees($companyId, $filters, $scope))
            ->select('employee_id', 'end_date', 'status');
        $this->inPeriod($q, 'end_date', $filters);

        if ($filters->status !== null) {
            $q->where('status', $filters->status);
        }

        foreach ($q->orderBy('id')->cursor() as $r) {
            yield [
                'employee_id' => (int) $r->employee_id,
                'date' => substr((string) $r->end_date, 0, 10),
                'group' => ['status' => (string) $r->status],
                'metrics' => ['contracts' => 1],
            ];
        }
    }
}
