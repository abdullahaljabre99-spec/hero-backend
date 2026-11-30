<?php

namespace App\Application\Actions\Lifecycle;

use App\Domain\Employee\Models\Employee;
use App\Domain\Lifecycle\Enums\LifecycleRequestStatus;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use App\Domain\Lifecycle\Models\Promotion;
use App\Domain\Lifecycle\Services\SalaryTimelineService;
use App\Domain\Organization\Models\Job;
use App\Domain\Payroll\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Creates a promotion request. Previous job/level/salary are snapshotted
 * from the employee now; the new level defaults to the new job's level
 * (jobs already carry `level`) unless explicitly supplied. A new salary is
 * optional — a promotion may be a title/level change only.
 */
class CreatePromotionAction
{
    public function __construct(private readonly SalaryTimelineService $timeline) {}

    /**
     * @param  array{new_job_id: int, new_level?: ?string, new_salary?: ?string, effective_date: string, reason: string}  $data
     *
     * @throws LifecycleException
     */
    public function execute(Employee $employee, array $data, int $userId): Promotion
    {
        return DB::transaction(function () use ($employee, $data, $userId) {
            $locked = Employee::withoutGlobalScopes()
                ->where('company_id', $employee->company_id)
                ->lockForUpdate()
                ->findOrFail($employee->id);

            if ($locked->status !== 'active') {
                throw LifecycleException::employeeNotActive();
            }

            $newJob = Job::withoutGlobalScopes()->where('company_id', $locked->company_id)->find($data['new_job_id']);

            if ($newJob === null) {
                throw LifecycleException::crossCompanyMismatch();
            }

            $positionEffectiveDate = $data['position_effective_date'] ?? $data['effective_date'];
            if ($this->timeline->hasOpenOperationOn($locked->company_id, $locked->id, $positionEffectiveDate)) {
                throw LifecycleException::duplicateOpenOperation($locked->id);
            }

            if ($locked->job_id === $newJob->id && ($data['new_level'] ?? $newJob->level) === $newJob->level && ! isset($data['new_salary'])) {
                throw LifecycleException::promotionInvalid('A promotion must change the job, the level or the salary.');
            }

            $previousJob = $locked->job_id ? Job::withoutGlobalScopes()->where('company_id', $locked->company_id)->find($locked->job_id) : null;

            $newSalary = null;
            $previousSalary = null;

            if (isset($data['new_salary'])) {
                if ($locked->current_salary === null) {
                    throw LifecycleException::employeeWithoutSalary($locked->id);
                }

                $previousSalary = Money::round((string) $locked->current_salary);
                $newSalary = Money::round((string) $data['new_salary']);

                if (Money::compare($newSalary, '0') <= 0 || Money::compare($newSalary, $previousSalary) === 0) {
                    throw LifecycleException::promotionInvalid('The new salary must be positive and different from the current salary.');
                }

                $salaryEffectiveDate = $data['salary_effective_date'] ?? ($data['position_effective_date'] ?? $data['effective_date']);
                if ($this->timeline->hasOpenOperationOn($locked->company_id, $locked->id, $salaryEffectiveDate)) {
                    throw LifecycleException::duplicateOpenOperation($locked->id);
                }
            }

            $salaryEffectiveDate = $data['salary_effective_date'] ?? null;
            $compatibilityEffectiveDate = $salaryEffectiveDate && $salaryEffectiveDate > $positionEffectiveDate
                ? $salaryEffectiveDate
                : $positionEffectiveDate;

            return Promotion::create([
                'company_id' => $locked->company_id,
                'employee_id' => $locked->id,
                'previous_job_id' => $previousJob?->id,
                'new_job_id' => $newJob->id,
                'previous_level' => $previousJob?->level,
                'new_level' => $data['new_level'] ?? $newJob->level,
                'previous_salary' => $previousSalary,
                'new_salary' => $newSalary,
                'salary_currency' => $newSalary !== null ? $locked->salary_currency : null,
                'effective_date' => $compatibilityEffectiveDate,
                'position_effective_date' => $positionEffectiveDate,
                'salary_effective_date' => $salaryEffectiveDate,
                'reason' => $data['reason'],
                'status' => LifecycleRequestStatus::Draft->value,
                'created_by_user_id' => $userId,
            ])->fresh();
        });
    }
}
