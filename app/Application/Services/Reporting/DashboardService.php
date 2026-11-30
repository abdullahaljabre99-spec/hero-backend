<?php

namespace App\Application\Services\Reporting;

use App\Application\DTOs\Reporting\ReportFilters;
use App\Application\Queries\Reporting\ReportRunner;
use App\Domain\Identity\Models\User;
use App\Domain\Reporting\Services\ReportRegistry;

/**
 * HR dashboard indicators (docs/MODULES.md §33 lists them as "may include").
 * Every indicator is a Phase 15 report run constrained by the intersection of
 * the dashboard scope and any report-specific permission scopes. Indicators
 * without all required grants are reported as unavailable.
 */
class DashboardService
{
    public function __construct(
        private readonly ReportRegistry $registry,
        private readonly ReportRunner $runner,
        private readonly ReportAccess $access,
    ) {}

    /**
     * @return array{indicators: array<string, mixed>, unavailable: list<string>}
     */
    public function indicators(User $user, int $companyId, ReportFilters $base): array
    {
        $with = fn (?string $status) => new ReportFilters(
            $base->from, $base->to, $base->branchId, $base->departmentId, $base->sectionId, $base->jobId, $base->employeeId, $status,
        );

        $unavailable = [];
        $run = function (string $indicator, string $report, ?string $status) use ($user, $companyId, $with, &$unavailable) {
            $definition = $this->registry->find($report);
            if ($definition === null) {
                $unavailable[] = $indicator;
                return null;
            }
            $permissions = array_merge(['dashboard.view'], $definition->extraPermissions());
            if (! $this->access->hasScopes($user, $companyId, $permissions)) {
                $unavailable[] = $indicator;

                return null;
            }

            $scope = $this->access->scopeForPermissions($user, $companyId, $permissions);

            return $this->runner->run($definition, $companyId, $with($status), $scope);
        };
        $sum = fn (?object $r, string $col) => $r === null ? null : array_sum(array_column($r->totals, $col));

        $indicators = [];

        // Employees on the roster as of `to` with current status active.
        $r = $run('total_employees', 'employees', 'active');
        $indicators['total_employees'] = $sum($r, 'records');

        $r = $run('new_employees', 'new_hires', null);
        $indicators['new_employees'] = $sum($r, 'hires');

        $r = $run('absence', 'attendance', null);
        $indicators['absence_days'] = $sum($r, 'absent_days');
        $indicators['late_days'] = $sum($r, 'late_days');
        $indicators['late_minutes'] = $sum($r, 'late_minutes');

        $r = $run('leaves', 'leave', 'approved');
        $indicators['approved_leave_requests'] = $sum($r, 'requests');
        $indicators['approved_leave_days'] = $r === null ? null : $this->moneySum($r->totals, 'days');

        $r = $run('overtime', 'overtime', null);
        $indicators['overtime_approved_minutes'] = $sum($r, 'approved_minutes');

        $r = $run('payroll_cost', 'payroll', null);
        $indicators['payroll_cost'] = $r === null ? null : array_map(fn ($t) => [
            'currency' => $t['currency'], 'period_status' => $t['period_status'], 'status' => $t['status'],
            'employees' => $t['employees'], 'gross_amount' => $t['gross_amount'], 'net_amount' => $t['net_amount'],
        ], $r->totals);

        $r = $run('terminations', 'terminations', 'closed');
        $indicators['closed_terminations'] = $sum($r, 'cases');

        $r = $run('contract_expiry', 'contracts', 'active');
        $indicators['contracts_expiring'] = $sum($r, 'contracts');

        $r = $run('document_expiry', 'documents', 'active');
        $indicators['documents_expiring'] = $sum($r, 'documents');

        return [
            'indicators' => array_filter($indicators, fn ($v) => $v !== null),
            'unavailable' => $unavailable,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $totals
     */
    private function moneySum(array $totals, string $col): string
    {
        $sum = '0.00';
        foreach ($totals as $t) {
            $sum = bcadd($sum, (string) $t[$col], 2);
        }

        return $sum;
    }
}
