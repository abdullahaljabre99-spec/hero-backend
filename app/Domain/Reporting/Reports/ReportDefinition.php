<?php

namespace App\Domain\Reporting\Reports;

use App\Application\DTOs\Reporting\EmployeeScope;
use App\Application\DTOs\Reporting\ReportFilters;
use App\Application\Queries\Reporting\ReportRunner;

/**
 * One read-only report. A report only describes WHICH persisted rows are
 * facts and WHICH numbers they carry; scoping, organization-as-of resolution,
 * aggregation and output shape are shared (ReportRunner).
 */
interface ReportDefinition
{
    public function key(): string;

    /** Permissions required IN ADDITION to `reports.view` (sensitive domains). */
    public function extraPermissions(): array;

    /** Whether `from`/`to` are required (period reports) or `to` is an optional as-of date. */
    public function usesPeriod(): bool;

    /** Extra grouping columns carried by facts, e.g. ['status'] or ['currency', 'status']. */
    public function groupColumns(): array;

    /** @return array<string, 'int'|'money'> metric name => type */
    public function metrics(): array;

    /**
     * @return iterable<array{employee_id: int, date: string, group: array<string, string>, metrics: array<string, int|string>}>
     */
    public function facts(int $companyId, ReportFilters $filters, EmployeeScope $scope): iterable;
}
