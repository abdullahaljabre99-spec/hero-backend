<?php

namespace App\Application\Actions\Lifecycle;

use App\Domain\Employee\Models\Employee;
use App\Domain\Lifecycle\Enums\LifecycleRequestStatus;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use App\Domain\Lifecycle\Models\LifecyclePayrollImpact;
use App\Domain\Lifecycle\Models\SalaryChange;
use App\Domain\Lifecycle\Models\SalaryChangeRequest;
use App\Domain\Lifecycle\Services\LifecycleExecutionGuard;
use App\Domain\Lifecycle\Services\SalaryTimelineService;
use App\Domain\Payroll\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Executes an APPROVED salary change request, all-or-nothing, in one
 * transaction: for every employee the salary is verified unchanged since
 * the request, the new salary is applied, the individual `salary_changes`
 * row is marked executed (= salary history) and the payroll impact is
 * produced (retroactive adjustments for closed periods, ADR-36). Any
 * failure rolls the whole operation back; a second execution is refused.
 */
class ExecuteSalaryChangeRequestAction
{
    public function __construct(
        private readonly LifecycleExecutionGuard $guard,
        private readonly SalaryTimelineService $timeline,
        private readonly CreateLifecyclePayrollImpactAction $payrollImpact,
    ) {}

    /**
     * @throws LifecycleException
     */
    public function execute(SalaryChangeRequest $request, int $userId): SalaryChangeRequest
    {
        return DB::transaction(function () use ($request, $userId) {
            $locked = SalaryChangeRequest::withoutGlobalScopes()
                ->where('company_id', $request->company_id)
                ->lockForUpdate()
                ->findOrFail($request->id);

            $this->guard->assertExecutable($locked);

            $changes = SalaryChange::withoutGlobalScopes()
                ->where('company_id', $locked->company_id)
                ->where('salary_change_request_id', $locked->id)
                ->orderBy('id')
                ->get();

            $employees = Employee::withoutGlobalScopes()
                ->where('company_id', $locked->company_id)
                ->whereIn('id', $changes->pluck('employee_id'))
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $effective = $locked->effective_date->toDateString();

            $stale = [];
            foreach ($changes as $change) {
                $employee = $employees[$change->employee_id];

                if ($employee->status !== 'active') {
                    throw LifecycleException::employeeNotActive();
                }

                if ($employee->current_salary === null || Money::compare((string) $employee->current_salary, (string) $change->old_salary) !== 0) {
                    $stale[] = $employee->id;
                }
            }

            if ($stale !== []) {
                throw LifecycleException::salaryChangedSinceRequest($stale);
            }

            foreach ($changes as $change) {
                $latest = $this->timeline->latestExecutedEffectiveDate($locked->company_id, $change->employee_id, $locked->id);

                if ($latest !== null && $latest > $effective) {
                    throw LifecycleException::outOfOrderExecution($change->employee_id);
                }
            }

            foreach ($changes as $change) {
                $employee = $employees[$change->employee_id];

                $employee->update(['current_salary' => $change->new_salary]);

                $change->update([
                    'status' => SalaryChange::STATUS_EXECUTED,
                    'executed_at' => now(),
                ]);

                $this->payrollImpact->execute(
                    $employee,
                    LifecyclePayrollImpact::SOURCE_SALARY_CHANGE,
                    $change->id,
                    (string) $change->old_salary,
                    (string) $change->new_salary,
                    $change->currency,
                    $effective,
                    $userId,
                );
            }

            $locked->update([
                'status' => LifecycleRequestStatus::Executed->value,
                'executed_by_user_id' => $userId,
                'executed_at' => now(),
            ]);

            return $locked->fresh('changes');
        });
    }
}
