<?php

namespace App\Application\DTOs\Reporting;

/**
 * The documented report filters (docs/MODULES.md §32): period, branch,
 * department, section, job, employee, status. Immutable; built from validated
 * input only. Organization filters are evaluated against the employee's
 * organization AS OF the date of each record (effective-dated history), not
 * the current snapshot.
 */
final class ReportFilters
{
    public function __construct(
        public readonly ?string $from = null,
        public readonly ?string $to = null,
        public readonly ?int $branchId = null,
        public readonly ?int $departmentId = null,
        public readonly ?int $sectionId = null,
        public readonly ?int $jobId = null,
        public readonly ?int $employeeId = null,
        public readonly ?string $status = null,
    ) {}

    /**
     * @param  array<string, mixed>  $input  validated input
     */
    public static function fromValidated(array $input): self
    {
        $int = fn (string $k): ?int => isset($input[$k]) && $input[$k] !== '' ? (int) $input[$k] : null;

        return new self(
            $input['from'] ?? null,
            $input['to'] ?? null,
            $int('branch_id'),
            $int('department_id'),
            $int('section_id'),
            $int('job_id'),
            $int('employee_id'),
            isset($input['status']) && $input['status'] !== '' ? (string) $input['status'] : null,
        );
    }

    public function hasOrganizationFilter(): bool
    {
        return $this->branchId !== null || $this->departmentId !== null
            || $this->sectionId !== null || $this->jobId !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'from' => $this->from,
            'to' => $this->to,
            'branch_id' => $this->branchId,
            'department_id' => $this->departmentId,
            'section_id' => $this->sectionId,
            'job_id' => $this->jobId,
            'employee_id' => $this->employeeId,
            'status' => $this->status,
        ];
    }
}
