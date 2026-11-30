<?php

namespace App\Domain\Reporting\Reports;

use App\Application\DTOs\Reporting\EmployeeScope;
use App\Application\DTOs\Reporting\ReportFilters;
use Illuminate\Support\Facades\DB;

class PayrollReport extends BaseReport
{
    public function key(): string
    {
        return 'payroll';
    }

    public function extraPermissions(): array
    {
        return ['payroll.view'];
    }

    public function groupColumns(): array
    {
        return ['currency', 'period_status', 'status'];
    }

    public function metrics(): array
    {
        return [
            'gross_amount' => 'money',
            'net_amount' => 'money',
        ];
    }

    public function facts(int $companyId, ReportFilters $filters, EmployeeScope $scope): iterable
    {
        $employeeIds = $this->visibleEmployees($companyId, $filters, $scope);

        $query = DB::table('payroll_employee_records')
            ->join('payroll_periods', 'payroll_periods.id', '=', 'payroll_employee_records.payroll_period_id')
            ->where('payroll_employee_records.company_id', $companyId)
            ->where('payroll_periods.company_id', $companyId)
            ->whereIn('payroll_employee_records.employee_id', $employeeIds)
            ->select([
                'payroll_employee_records.employee_id',
                'payroll_employee_records.currency',
                'payroll_employee_records.status',
                'payroll_employee_records.gross_amount',
                'payroll_employee_records.net_amount',
                'payroll_periods.status as period_status',
                'payroll_periods.end_date',
            ]);

        $this->inPeriod($query, 'payroll_periods.end_date', $filters);

        foreach ($query->orderBy('payroll_employee_records.id')->cursor() as $row) {
            yield [
                'employee_id' => (int) $row->employee_id,
                'date' => substr((string) $row->end_date, 0, 10),
                'group' => [
                    'currency' => (string) $row->currency,
                    'period_status' => (string) $row->period_status,
                    'status' => (string) $row->status,
                ],
                'metrics' => [
                    'gross_amount' => (string) $row->gross_amount,
                    'net_amount' => (string) $row->net_amount,
                ],
            ];
        }
    }
}
