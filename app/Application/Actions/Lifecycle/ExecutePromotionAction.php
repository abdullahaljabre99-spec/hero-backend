<?php

namespace App\Application\Actions\Lifecycle;

use App\Application\Actions\Employee\TransferEmployeeAction;
use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Lifecycle\Enums\LifecycleRequestStatus;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use App\Domain\Lifecycle\Models\LifecyclePayrollImpact;
use App\Domain\Lifecycle\Models\Promotion;
use App\Domain\Lifecycle\Services\LifecycleExecutionGuard;
use App\Domain\Lifecycle\Services\OrganizationHistoryOrderGuard;
use App\Domain\Lifecycle\Services\SalaryTimelineService;
use App\Domain\Payroll\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Executes an approved promotion atomically: job change through the Phase 5
 * TransferEmployeeAction (so the ONE organization history mechanism is
 * reused and linked via source_operation_*), the optional salary change
 * (current_salary + payroll impact, ADR-36), and the promotion row as the
 * level/salary history.
 */
class ExecutePromotionAction
{
    public function __construct(
        private readonly LifecycleExecutionGuard $guard,
        private readonly OrganizationHistoryOrderGuard $historyOrder,
        private readonly SalaryTimelineService $timeline,
        private readonly TransferEmployeeAction $transfer,
        private readonly CreateLifecyclePayrollImpactAction $payrollImpact,
    ) {}

    /**
     * @throws LifecycleException
     */
    public function execute(Promotion $promotion, int $userId): Promotion
    {
        $actorId = auth()->id();
        if ($actorId === null || (int) $actorId !== $userId) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        return DB::transaction(function () use ($promotion, $actorId) {
            $actor = User::withoutGlobalScopes()
                ->lockForUpdate()
                ->findOrFail($actorId);

            $locked = Promotion::withoutGlobalScopes()
                ->where('company_id', $promotion->company_id)
                ->lockForUpdate()
                ->findOrFail($promotion->id);

            $employee = Employee::withoutGlobalScopes()
                ->where('company_id', $locked->company_id)
                ->lockForUpdate()
                ->findOrFail($locked->employee_id);

            Gate::forUser($actor)->authorize('execute', $locked);
            if (! app(ReportAccess::class)->canSeeEmployeeWithinAnyGrantedPermission(
                $actor,
                (int) $locked->company_id,
                ['promotions.execute'],
                (int) $employee->id,
            )) {
                throw new AuthorizationException('You do not have permission to perform this action.');
            }

            $this->guard->assertExecutable($locked);

            if ($employee->status !== 'active') {
                throw LifecycleException::employeeNotActive();
            }

            if ($employee->job_id !== $locked->previous_job_id) {
                throw LifecycleException::employeeJobChanged();
            }

            $positionEffective = ($locked->position_effective_date ?? $locked->effective_date)->toDateString();
            $salaryEffective = ($locked->salary_effective_date ?? $locked->effective_date)->toDateString();

            if ($locked->new_salary !== null) {
                if ($employee->current_salary === null || Money::compare((string) $employee->current_salary, (string) $locked->previous_salary) !== 0) {
                    throw LifecycleException::salaryChangedSinceRequest([$employee->id]);
                }

                $latest = $this->timeline->latestExecutedEffectiveDate($locked->company_id, $employee->id, null, $locked->id);

                if ($latest !== null && $latest > $salaryEffective) {
                    throw LifecycleException::outOfOrderExecution($employee->id);
                }
            }

            if ($locked->new_job_id !== $employee->job_id) {
                $this->historyOrder->assertNotBeforeLatest($employee, $positionEffective);

                $this->transfer->execute(
                    $employee,
                    ['job_id' => $locked->new_job_id, 'effective_date' => $positionEffective, 'reason' => $locked->reason],
                    $locked,
                );

                $employee = $employee->fresh();
            }

            if ($locked->new_salary !== null) {
                $employee->update(['current_salary' => $locked->new_salary]);

                $this->payrollImpact->execute(
                    $employee,
                    LifecyclePayrollImpact::SOURCE_PROMOTION,
                    $locked->id,
                    (string) $locked->previous_salary,
                    (string) $locked->new_salary,
                    $locked->salary_currency,
                    $salaryEffective,
                    $actorId,
                );
            }

            $locked->update([
                'status' => LifecycleRequestStatus::Executed->value,
                'executed_by_user_id' => $actorId,
                'executed_at' => now(),
            ]);

            return $locked->fresh();
        });
    }
}
