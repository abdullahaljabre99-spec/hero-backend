<?php

namespace App\Application\Actions\Termination;

use App\Domain\Employee\Models\Employee;
use App\Domain\Termination\Enums\TerminationCaseStatus;
use App\Domain\Termination\Exceptions\TerminationException;
use App\Domain\Termination\Models\TerminationCase;
use App\Domain\Termination\Models\TerminationReason;
use App\Domain\Termination\Services\TerminationHistory;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Termination initiation (draft). Save != Submit (docs/CLAUDE.md §43). */
class CreateTerminationCaseAction
{
    public function __construct(private readonly TerminationHistory $history) {}

    /**
     * @param  array{employee_id: int, termination_reason_id: int, effective_date: string, request_date?: ?string, notes?: ?string}  $data
     *
     * @throws TerminationException
     */
    public function execute(int $companyId, array $data, int $userId, ?int $actorEmployeeId): TerminationCase
    {
        // The company comes from the route and every referenced record is re-read inside it:
        // a client-supplied id from another tenant is simply "not found".
        $employee = Employee::withoutGlobalScopes()->where('company_id', $companyId)->findOrFail($data['employee_id']);
        $reason = TerminationReason::withoutGlobalScopes()->where('company_id', $companyId)->findOrFail($data['termination_reason_id']);

        if ($actorEmployeeId !== null && (int) $actorEmployeeId === (int) $employee->id) {
            throw TerminationException::selfAction();
        }

        if (! $reason->is_active) {
            throw TerminationException::reasonInactive();
        }

        $status = (string) ($employee->status ?? 'active');
        if (in_array($status, ['terminated', 'resigned', 'inactive'], true)) {
            throw TerminationException::employeeNotActive($status);
        }

        $requestDate = $data['request_date'] ?? null;
        if ($requestDate !== null && $data['effective_date'] < $requestDate) {
            throw TerminationException::invalidDates();
        }

        try {
            return DB::transaction(function () use ($companyId, $data, $userId, $employee, $status, $requestDate) {
                $open = TerminationCase::withoutGlobalScopes()
                    ->where('company_id', $companyId)
                    ->where('employee_id', $employee->id)
                    ->whereNotNull('open_employee_key')
                    ->lockForUpdate()
                    ->exists();

                if ($open) {
                    throw TerminationException::openCaseExists();
                }

                $case = TerminationCase::withoutGlobalScopes()->create([
                    'company_id' => $companyId,
                    'employee_id' => $employee->id,
                    'termination_reason_id' => $data['termination_reason_id'],
                    'status' => TerminationCaseStatus::Draft,
                    'request_date' => $requestDate,
                    'effective_date' => $data['effective_date'],
                    'notes' => $data['notes'] ?? null,
                    'employee_status_at_initiation' => $status,
                    'manager_employee_id' => $employee->manager_id,
                    'open_employee_key' => $employee->id,
                    'created_by_user_id' => $userId,
                ]);

                $this->history->record($case, 'created', $userId, null, TerminationCaseStatus::Draft->value, $data['notes'] ?? null);

                return $case->fresh();
            });
        } catch (UniqueConstraintViolationException) {
            // Concurrent creation lost the race on the one-open-case-per-employee unique key.
            throw TerminationException::openCaseExists();
        }
    }
}
