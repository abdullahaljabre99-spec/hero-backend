<?php

namespace App\Domain\Reporting\Reports;

use App\Application\DTOs\Reporting\EmployeeScope;
use App\Application\DTOs\Reporting\ReportFilters;
use Illuminate\Support\Facades\DB;

/**
 * Employee documents whose expiry_date falls in the period (document expiry). Documents without an expiry date are never listed. status filters employee_documents.status.
 */
class DocumentsReport extends BaseReport
{
    public function key(): string
    {
        return 'documents';
    }

    public function extraPermissions(): array
    {
        return ['employee_documents.view'];
    }

    public function groupColumns(): array
    {
        return ['status'];
    }

    public function metrics(): array
    {
        return ['documents' => 'int'];
    }

    public function facts(int $companyId, ReportFilters $filters, EmployeeScope $scope): iterable
    {
        $q = DB::table('employee_documents')
            ->where('company_id', $companyId)
            ->whereIn('employee_id', $this->visibleEmployees($companyId, $filters, $scope))
            ->select('employee_id', 'expiry_date', 'status');
        $this->inPeriod($q, 'expiry_date', $filters);

        if ($filters->status !== null) {
            $q->where('status', $filters->status);
        }

        foreach ($q->orderBy('id')->cursor() as $r) {
            yield [
                'employee_id' => (int) $r->employee_id,
                'date' => substr((string) $r->expiry_date, 0, 10),
                'group' => ['status' => (string) $r->status],
                'metrics' => ['documents' => 1],
            ];
        }
    }
}
