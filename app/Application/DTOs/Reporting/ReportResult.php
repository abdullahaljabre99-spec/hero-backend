<?php

namespace App\Application\DTOs\Reporting;

final class ReportResult
{
    /**
     * @param  list<string>  $columns
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $totals
     */
    public function __construct(
        public readonly string $report,
        public readonly array $columns,
        public readonly array $rows,
        public readonly array $totals,
    ) {}
}
