<?php

namespace App\Domain\Reporting\Services;

use App\Domain\Reporting\Reports\AttendanceReport;
use App\Domain\Reporting\Reports\ContractsReport;
use App\Domain\Reporting\Reports\DocumentsReport;
use App\Domain\Reporting\Reports\EmployeesReport;
use App\Domain\Reporting\Reports\LeaveReport;
use App\Domain\Reporting\Reports\NewHiresReport;
use App\Domain\Reporting\Reports\OvertimeReport;
use App\Domain\Reporting\Reports\PayrollReport;
use App\Domain\Reporting\Reports\ReportDefinition;
use App\Domain\Reporting\Reports\TerminationsReport;

/**
 * The fixed set of Phase 15 reports. docs/ do not define a report catalogue,
 * so each entry is a thin, read-only aggregate over one persisted source
 * (see PHASE_15_IMPLEMENTATION_REPORT.md for the per-report definition).
 */
class ReportRegistry
{
    /** @var array<string, ReportDefinition> */
    private array $reports = [];

    public function __construct()
    {
        foreach ([
            new EmployeesReport, new NewHiresReport, new AttendanceReport, new LeaveReport,
            new OvertimeReport, new ContractsReport, new DocumentsReport,
            new TerminationsReport, new PayrollReport,
        ] as $report) {
            $this->reports[$report->key()] = $report;
        }
    }

    public function find(string $key): ?ReportDefinition
    {
        return $this->reports[$key] ?? null;
    }

    /**
     * @return array<string, ReportDefinition>
     */
    public function all(): array
    {
        return $this->reports;
    }
}
