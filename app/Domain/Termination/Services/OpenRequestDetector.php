<?php

namespace App\Domain\Termination\Services;

use Illuminate\Support\Facades\DB;

/**
 * Finds requests of the employee that are still open in their own module
 * (docs/CLAUDE.md §42 "Termination during an active request"). Read-only:
 * this service never approves, rejects, cancels or deletes anything.
 */
class OpenRequestDetector
{
    /** request_type => [table, open statuses] */
    private const SOURCES = [
        'leave_request' => ['leave_requests', ['pending', 'returned']],
        'overtime_assignment' => ['overtime_assignments', ['draft', 'pending_hr', 'returned']],
        'financial_request' => ['financial_requests', ['draft', 'submitted', 'under_review', 'pending_approval', 'approved', 'pending_disbursement']],
        'attendance_correction_request' => ['attendance_correction_requests', ['submitted', 'approved']],
        'promotion' => ['promotions', ['draft', 'submitted', 'approved']],
        'transfer_request' => ['transfer_requests', ['draft', 'submitted', 'approved']],
    ];

    /**
     * @return array<int, array{request_type: string, request_id: int, status: string}>
     */
    public function detect(int $companyId, int $employeeId): array
    {
        $found = [];

        foreach (self::SOURCES as $type => [$table, $statuses]) {
            $rows = DB::table($table)
                ->where('company_id', $companyId)
                ->where('employee_id', $employeeId)
                ->whereIn('status', $statuses)
                ->get(['id', 'status']);

            foreach ($rows as $row) {
                $found[] = ['request_type' => $type, 'request_id' => (int) $row->id, 'status' => (string) $row->status];
            }
        }

        // Salary changes hang off a request that may cover several employees.
        $salary = DB::table('salary_change_requests as r')
            ->join('salary_changes as c', 'c.salary_change_request_id', '=', 'r.id')
            ->where('r.company_id', $companyId)
            ->where('c.employee_id', $employeeId)
            ->whereIn('r.status', ['draft', 'submitted', 'approved'])
            ->get(['r.id', 'r.status']);

        foreach ($salary as $row) {
            $found[] = ['request_type' => 'salary_change_request', 'request_id' => (int) $row->id, 'status' => (string) $row->status];
        }

        return $found;
    }

    public function isStillOpen(int $companyId, int $employeeId, string $requestType, int $requestId): bool
    {
        foreach ($this->detect($companyId, $employeeId) as $row) {
            if ($row['request_type'] === $requestType && $row['request_id'] === $requestId) {
                return true;
            }
        }

        return false;
    }
}
