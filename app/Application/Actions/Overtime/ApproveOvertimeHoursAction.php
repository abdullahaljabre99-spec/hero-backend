<?php

namespace App\Application\Actions\Overtime;

use App\Application\Services\Overtime\OvertimeActionAccess;
use App\Domain\Identity\Models\User;
use App\Domain\Overtime\Enums\OvertimeResultStatus;
use App\Domain\Overtime\Exceptions\OvertimeTransitionException;
use App\Domain\Overtime\Exceptions\OvertimeValidationException;
use App\Domain\Overtime\Models\OvertimeResult;
use App\Domain\Overtime\Services\OvertimeCalculationService;
use App\Domain\Overtime\Services\OvertimeRuleService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * docs/WORKFLOWS.md §11 "Hours Approval" step. Sets `approved_minutes`
 * (defaulting to the calculation service's rounded/capped suggestion when
 * the caller does not supply an explicit override — "actual hours
 * lower/higher than assignment follow company policy" is a human
 * decision, never silently computed beyond the documented rounding/cap
 * rule) and advances the result to `approved_for_payroll`, the
 * documented Phase 8 -> Phase 9 handoff point
 * (docs/ARCHITECTURE.md §16).
 *
 * Enforces the company's per-day and per-month overtime caps
 * (docs/DATABASE.md §23 "maximum overtime") across all of the employee's
 * OTHER already-approved-for-payroll results, in addition to the
 * per-assignment cap already applied by the suggestion.
 */
class ApproveOvertimeHoursAction
{
    public function __construct(
        private readonly OvertimeCalculationService $calculationService,
        private readonly OvertimeRuleService $ruleService,
        private readonly OvertimeActionAccess $actionAccess,
    ) {}

    /**
     * @throws OvertimeTransitionException
     * @throws OvertimeValidationException
     * @throws ModelNotFoundException
     */
    public function execute(int $companyId, int $resultId, User $actor, ?int $approvedMinutesOverride = null): OvertimeResult
    {
        return DB::transaction(function () use ($companyId, $resultId, $actor, $approvedMinutesOverride) {
            /** @var OvertimeResult $result */
            $result = OvertimeResult::forCompany($companyId)->lockForUpdate()->findOrFail($resultId);
            $this->actionAccess->authorizeEmployee(
                $actor,
                $companyId,
                (int) $result->employee_id,
                'overtime.results.approve_hours',
                excludeOwnEmployee: true,
            );

            $current = $result->status instanceof OvertimeResultStatus
                ? $result->status
                : OvertimeResultStatus::from($result->status);

            if (! $current->canTransitionTo(OvertimeResultStatus::ApprovedForPayroll)) {
                throw new OvertimeTransitionException($current->value, OvertimeResultStatus::ApprovedForPayroll->value, 'overtime result');
            }

            $rule = $this->ruleService->forCompany($companyId);

            $approvedMinutes = $approvedMinutesOverride
                ?? $this->calculationService->suggestApprovedMinutes((int) $result->actual_minutes, $rule);

            if ($approvedMinutes < 0) {
                throw OvertimeValidationException::belowMinimumOvertimeMinutes(0);
            }

            if ($rule->maximum_overtime_minutes_per_assignment !== null && $approvedMinutes > $rule->maximum_overtime_minutes_per_assignment) {
                throw OvertimeValidationException::exceedsMaximumOvertimeMinutes($rule->maximum_overtime_minutes_per_assignment);
            }

            if ($rule->maximum_overtime_minutes_per_day !== null) {
                $dayTotal = $this->sumApprovedMinutes($companyId, $result->employee_id, $result->id)
                    ->whereDate('date', $result->date->toDateString())
                    ->sum('approved_minutes');

                if (($dayTotal + $approvedMinutes) > $rule->maximum_overtime_minutes_per_day) {
                    throw OvertimeValidationException::exceedsMaximumOvertimeMinutes($rule->maximum_overtime_minutes_per_day);
                }
            }

            if ($rule->maximum_overtime_minutes_per_month !== null) {
                $monthTotal = $this->sumApprovedMinutes($companyId, $result->employee_id, $result->id)
                    ->whereYear('date', $result->date->year)
                    ->whereMonth('date', $result->date->month)
                    ->sum('approved_minutes');

                if (($monthTotal + $approvedMinutes) > $rule->maximum_overtime_minutes_per_month) {
                    throw OvertimeValidationException::exceedsMaximumOvertimeMinutes($rule->maximum_overtime_minutes_per_month);
                }
            }

            $result->forceFill([
                'approved_minutes' => $approvedMinutes,
                'status' => OvertimeResultStatus::ApprovedForPayroll,
                'hours_decided_by_user_id' => $actor->id,
                'hours_decided_at' => now(),
                'payroll_ready_at' => now(),
            ])->save();

            return $result->fresh();
        });
    }

    private function sumApprovedMinutes(int $companyId, int $employeeId, int $excludeResultId)
    {
        return OvertimeResult::forCompany($companyId)
            ->where('employee_id', $employeeId)
            ->where('id', '!=', $excludeResultId)
            ->where('status', OvertimeResultStatus::ApprovedForPayroll);
    }
}
