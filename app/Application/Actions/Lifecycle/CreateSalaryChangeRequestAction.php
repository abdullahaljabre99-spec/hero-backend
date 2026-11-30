<?php

namespace App\Application\Actions\Lifecycle;

use App\Domain\Employee\Models\Employee;
use App\Domain\Lifecycle\Enums\LifecycleRequestStatus;
use App\Domain\Lifecycle\Enums\SalaryChangeTargetScope;
use App\Domain\Lifecycle\Enums\SalaryChangeType;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use App\Domain\Lifecycle\Models\SalaryChange;
use App\Domain\Lifecycle\Models\SalaryChangeRequest;
use App\Domain\Lifecycle\Services\SalaryTimelineService;
use App\Domain\Organization\Models\Department;
use App\Domain\Payroll\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Creates a single- or bulk salary change request (docs/WORKFLOWS.md §13).
 * The originating request is one row; every affected employee gets their OWN
 * `salary_changes` row with the old and new salary computed now with bcmath,
 * so each outcome of a bulk operation stays individually auditable.
 *
 * Targets:
 *  - employees   : explicit list (each entry may carry its own new_salary
 *                  for `absolute`); an ineligible employee is refused.
 *  - department  : every eligible ACTIVE employee of the department.
 *  - all_eligible: every eligible ACTIVE employee of the company.
 * "Eligible" = active with a positive base salary. No pay-grade or legal
 * rule is invented.
 */
class CreateSalaryChangeRequestAction
{
    public function __construct(private readonly SalaryTimelineService $timeline) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws LifecycleException
     */
    public function execute(int $companyId, array $data, int $userId): SalaryChangeRequest
    {
        $type = SalaryChangeType::from($data['change_type']);
        $scope = SalaryChangeTargetScope::from($data['target_scope'] ?? SalaryChangeTargetScope::Employees->value);
        $percentage = $data['percentage'] ?? null;

        if ($type === SalaryChangeType::Percentage) {
            if ($percentage === null || Money::compare((string) $percentage, '0') === 0 || Money::compare((string) $percentage, '-100') <= 0) {
                throw LifecycleException::invalidSalaryInput('A non-zero percentage greater than -100 is required.');
            }
        }

        if ($type === SalaryChangeType::Absolute && $scope !== SalaryChangeTargetScope::Employees) {
            throw LifecycleException::invalidSalaryInput('Absolute salary changes require an explicit employee list with a new salary for each.');
        }

        return DB::transaction(function () use ($companyId, $data, $userId, $type, $scope, $percentage) {
            $departmentId = null;

            if ($scope === SalaryChangeTargetScope::Department) {
                $departmentId = Department::withoutGlobalScopes()->where('company_id', $companyId)->findOrFail($data['department_id'] ?? 0)->id;
            }

            $targets = $this->resolveTargets($companyId, $scope, $data, $departmentId);

            if ($targets->isEmpty()) {
                throw LifecycleException::noTargets();
            }

            $request = SalaryChangeRequest::create([
                'company_id' => $companyId,
                'change_type' => $type->value,
                'percentage' => $type === SalaryChangeType::Percentage ? $percentage : null,
                'target_scope' => $scope->value,
                'target_department_id' => $departmentId,
                'reason' => $data['reason'],
                'effective_date' => $data['effective_date'],
                'attachment_path' => $data['attachment_path'] ?? null,
                'status' => LifecycleRequestStatus::Draft->value,
                'created_by_user_id' => $userId,
            ]);

            $absolute = collect($data['employees'] ?? [])->keyBy('employee_id');

            foreach ($targets as $employee) {
                if ($this->timeline->hasOpenOperationOn($companyId, $employee->id, $data['effective_date'])) {
                    throw LifecycleException::duplicateOpenOperation($employee->id);
                }

                $old = (string) $employee->current_salary;

                if ($type === SalaryChangeType::Percentage) {
                    $factor = Money::add('1', Money::div((string) $percentage, '100'));
                    $new = Money::round(Money::mul($old, $factor));
                } else {
                    $new = Money::round((string) ($absolute[$employee->id]['new_salary'] ?? '0'));
                }

                if (Money::compare($new, '0') <= 0) {
                    throw LifecycleException::invalidSalaryInput(sprintf('The new salary for employee %d must be positive.', $employee->id));
                }

                if (Money::compare($new, $old) === 0) {
                    throw LifecycleException::invalidSalaryInput(sprintf('The new salary for employee %d equals the current salary.', $employee->id));
                }

                SalaryChange::create([
                    'company_id' => $companyId,
                    'salary_change_request_id' => $request->id,
                    'employee_id' => $employee->id,
                    'currency' => $employee->salary_currency,
                    'old_salary' => Money::round($old),
                    'new_salary' => $new,
                    'percentage' => $type === SalaryChangeType::Percentage ? $percentage : null,
                    'effective_date' => $data['effective_date'],
                    'status' => SalaryChange::STATUS_PENDING,
                ]);
            }

            return $request->fresh('changes');
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return Collection<int, Employee>
     */
    private function resolveTargets(int $companyId, SalaryChangeTargetScope $scope, array $data, ?int $departmentId): Collection
    {
        $query = Employee::withoutGlobalScopes()->where('company_id', $companyId)->orderBy('id');

        if ($scope === SalaryChangeTargetScope::Employees) {
            $ids = collect($data['employees'] ?? [])->pluck('employee_id')->unique()->values();

            $employees = (clone $query)->whereIn('id', $ids)->get();

            if ($employees->count() !== $ids->count()) {
                // An id that is not in THIS company is indistinguishable from a missing one (tenant isolation).
                throw LifecycleException::crossCompanyMismatch();
            }

            foreach ($employees as $employee) {
                if ($employee->status !== 'active') {
                    throw LifecycleException::employeeNotActive();
                }

                if ($employee->current_salary === null || Money::compare((string) $employee->current_salary, '0') <= 0) {
                    throw LifecycleException::employeeWithoutSalary($employee->id);
                }
            }

            return $employees;
        }

        $query->where('status', 'active')->whereNotNull('current_salary')->where('current_salary', '>', 0);

        if ($scope === SalaryChangeTargetScope::Department) {
            $query->where('department_id', $departmentId);
        }

        return $query->get();
    }
}
