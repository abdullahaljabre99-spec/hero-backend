<?php

namespace App\Application\Actions\Overtime;

use App\Application\Services\Overtime\OvertimeActionAccess;
use App\Domain\Identity\Models\User;
use App\Domain\Overtime\Enums\OvertimeAssignmentStatus;
use App\Domain\Overtime\Enums\OvertimeResultStatus;
use App\Domain\Overtime\Exceptions\OvertimeTransitionException;
use App\Domain\Overtime\Exceptions\OvertimeValidationException;
use App\Domain\Overtime\Models\OvertimeAssignment;
use App\Domain\Overtime\Models\OvertimeResult;
use App\Domain\Overtime\Services\OvertimeCalculationService;
use App\Domain\Overtime\Services\OvertimeRuleService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * docs/WORKFLOWS.md §11 main flow: "Employee Performs Work -> Attendance
 * Evidence -> Actual Calculation". Mirrors
 * App\Application\Actions\Attendance\CalculateDailyAttendanceAction's
 * "recalculation overwrites the same row" idempotency pattern: calling
 * this repeatedly for the same assignment (e.g. after more punches
 * arrive) updates the same overtime_results row, bumping
 * calculation_version, rather than creating duplicates.
 *
 * Only an `approved` assignment may be calculated — docs/CLAUDE.md §20
 * "Overtime requires an approved assignment".
 */
class CalculateOvertimeResultAction
{
    public function __construct(
        private readonly OvertimeCalculationService $calculationService,
        private readonly OvertimeRuleService $ruleService,
        private readonly OvertimeActionAccess $actionAccess,
    ) {}

    /**
     * @throws OvertimeValidationException
     * @throws ModelNotFoundException
     */
    public function execute(int $companyId, int $assignmentId, User $actor): OvertimeResult
    {
        return DB::transaction(function () use ($companyId, $assignmentId, $actor) {
            /** @var OvertimeAssignment $assignment */
            $assignment = OvertimeAssignment::forCompany($companyId)->lockForUpdate()->findOrFail($assignmentId);

            /** @var OvertimeResult|null $result */
            $result = OvertimeResult::forCompany($companyId)
                ->where('overtime_assignment_id', $assignment->id)
                ->lockForUpdate()
                ->first();

            $this->actionAccess->authorizeEmployee(
                $actor,
                $companyId,
                (int) $assignment->employee_id,
                'overtime.results.calculate',
            );

            $current = $assignment->status instanceof OvertimeAssignmentStatus
                ? $assignment->status
                : OvertimeAssignmentStatus::from($assignment->status);

            if ($current !== OvertimeAssignmentStatus::Approved) {
                throw OvertimeValidationException::assignmentNotApproved();
            }

            $rule = $this->ruleService->forCompany($companyId);
            $computed = $this->calculationService->calculate($assignment, $rule);

            $existingStatus = $result?->status instanceof OvertimeResultStatus
                ? $result->status
                : ($result ? OvertimeResultStatus::from($result->status) : null);

            $targetStatus = OvertimeResultStatus::from($computed['status']);

            // Recalculation freely moves between the non-terminal states
            // (pending_calculation / insufficient_evidence /
            // pending_hours_approval) as attendance evidence changes; it
            // never overwrites a decision that has already been made
            // (approved_for_payroll / rejected are terminal here).
            if ($existingStatus !== null && $existingStatus->isTerminal()) {
                throw new OvertimeTransitionException($existingStatus->value, $targetStatus->value, 'overtime result');
            }

            $attributes = [
                'company_id' => $companyId,
                'overtime_assignment_id' => $assignment->id,
                'employee_id' => $assignment->employee_id,
                'date' => $assignment->date->toDateString(),
                'shift_id' => $computed['shift_id'],
                'attendance_daily_result_id' => $computed['attendance_daily_result_id'],
                'expected_minutes' => $assignment->expected_minutes,
                'actual_minutes' => $computed['actual_minutes'],
                'day_type' => $computed['day_type'],
                'calculation_method' => 'v1',
                'calculation_version' => ($result?->calculation_version ?? 0) + 1,
                'status' => $targetStatus,
                'calculated_at' => now(),
                'rejection_reason' => $computed['rejection_reason'],
            ];

            if ($result === null) {
                $result = OvertimeResult::create($attributes);
            } else {
                $result->forceFill($attributes)->save();
            }

            return $result->fresh();
        });
    }
}
