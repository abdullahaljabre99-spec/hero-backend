<?php

namespace App\Application\Actions\Employee;

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Lifecycle\Enums\ProbationStatus;
use App\Domain\Lifecycle\Models\ProbationRecord;
use App\Application\Actions\Lifecycle\CreateContractAction;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveBalanceService;
use App\Domain\Organization\Models\Branch;
use App\Domain\Organization\Models\Department;
use App\Domain\Organization\Models\Job;
use App\Domain\Organization\Models\Section;
use App\Domain\Organization\Models\Unit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateEmployeeAction
{
    public function __construct(
        private readonly CreateContractAction $createContract,
        private readonly LeaveBalanceService $leaveBalances,
    ) {}

    /**
     * Deliberately does NOT use a $company->employees() relation. That
     * relation does not exist on the supplied Company model (not in the
     * evidence bundle for this build), and adding one would mean
     * modifying a Phase 2 file without being able to see its current
     * content — risking clobbering existing relations. Using an explicit
     * company_id assignment achieves the identical tenant-safe result
     * without touching Company.php, following the same explicit-query
     * precedent already used for the non-apiResource nested routes in
     * routes/api.php (companies/{company}/users/{user}/roles).
     */
    public function execute(
        Company $company,
        array $data,
        User $actor,
        ReportAccess $access,
    ): Employee {
        $companyId = (int) $company->id;
        $actorId = (int) $actor->id;

        return DB::transaction(function () use ($companyId, $actorId, $data, $access): Employee {
            $lockedCompany = Company::query()->lockForUpdate()->find($companyId);
            $lockedActor = User::withoutGlobalScopes()->lockForUpdate()->find($actorId);

            if ($lockedCompany === null
                || $lockedActor === null
                || $lockedActor->status !== 'active'
                || $lockedActor->company_id === null
                || (int) $lockedActor->company_id !== $companyId) {
                throw new AuthorizationException('You do not have permission to perform this action.');
            }

            if ($lockedCompany->status !== 'active') {
                throw new AuthorizationException('You do not have permission to perform this action.');
            }

            if (array_key_exists('company_id', $data)) {
                $requestedCompanyId = filter_var($data['company_id'], FILTER_VALIDATE_INT);
                if ($requestedCompanyId === false || $requestedCompanyId !== $companyId) {
                    throw ValidationException::withMessages([
                        'company_id' => ['The selected company does not match the route company.'],
                    ]);
                }
            }
            $organization = $this->lockAndValidateDestination($companyId, $data);
            $permissions = ['employees.create'];
            if (array_key_exists('current_salary', $data) || array_key_exists('salary_currency', $data)) {
                $permissions[] = 'employees.pay.manage';
            }
            if (array_key_exists('termination_date', $data)) {
                $permissions[] = 'employees.lifecycle.manage';
            }
            if (array_key_exists('probation_start_date', $data) || array_key_exists('probation_end_date', $data)) {
                $permissions[] = 'probation.manage';
            }

            foreach ($permissions as $permission) {
                if (! $access->hasScope($lockedActor, $companyId, $permission, true)
                    || ! $access->canAccessEmployeeCreationDestination(
                        $lockedActor,
                        $companyId,
                        $permission,
                        $organization,
                        true,
                    )) {
                    throw new AuthorizationException('You do not have permission to perform this action.');
                }
            }

            $this->assertManagerAssignment($lockedActor, $companyId, $data, $access);

            $contractEndDate = $data['contract_end_date'] ?? null;
            $employeeData = $data;
            unset($employeeData['contract_end_date']);

            $employee = Employee::create(array_merge($employeeData, ['company_id' => $companyId]));

            if (! empty($data['probation_start_date']) && ! empty($data['probation_end_date'])) {
                ProbationRecord::create([
                    'company_id' => $companyId,
                    'employee_id' => $employee->id,
                    'start_date' => $data['probation_start_date'],
                    'planned_end_date' => $data['probation_end_date'],
                    'status' => ProbationStatus::Active->value,
                    'created_by_user_id' => $lockedActor->id,
                ]);
            }

            if ($contractEndDate !== null) {
                $contractStartDate = $employee->work_start_date?->toDateString()
                    ?? $employee->hire_date?->toDateString();
                if ($contractStartDate !== null) {
                    $this->createContract->execute($employee, [
                        'contract_type' => 'عقد عمل',
                        'start_date' => $contractStartDate,
                        'end_date' => $contractEndDate,
                    ], $actorId);
                }
            }

            $periodYear = (int) now()->year;
            LeaveType::forCompany($companyId)
                ->where('status', 'active')
                ->get()
                ->each(fn (LeaveType $leaveType) => $this->leaveBalances->findOrCreateAccount(
                    $companyId,
                    (int) $employee->id,
                    (int) $leaveType->id,
                    $periodYear,
                ));

            return $employee;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertManagerAssignment(
        User $actor,
        int $companyId,
        array $data,
        ReportAccess $access,
    ): void {
        $managerEmployeeId = $access->scopeFor($actor, $companyId, 'employees.create')->managerEmployeeId();

        if ($managerEmployeeId === null) {
            return;
        }

        if ($actor->employee_id === null
            || (int) $actor->employee_id !== $managerEmployeeId
            || ! array_key_exists('manager_id', $data)
            || $data['manager_id'] === null
            || (int) $data['manager_id'] !== $managerEmployeeId) {
            throw ValidationException::withMessages([
                'manager_id' => ['The selected manager must be your linked employee record.'],
            ]);
        }
    }

    /**
     * Lock and validate destination rows before the grant is rechecked.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function lockAndValidateDestination(int $companyId, array $data): array
    {
        $branchId = $this->nullableOrganizationId($data, 'branch_id');
        $departmentId = $this->nullableOrganizationId($data, 'department_id');
        $sectionId = $this->nullableOrganizationId($data, 'section_id');
        $unitId = $this->nullableOrganizationId($data, 'unit_id');
        $jobId = $this->nullableOrganizationId($data, 'job_id');

        $branch = $branchId === null
            ? null
            : Branch::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->lockForUpdate()
                ->find($branchId);
        if ($branchId !== null && ($branch === null || $branch->status !== 'active')) {
            throw ValidationException::withMessages([
                'branch_id' => ['The selected branch is invalid or inactive for this company.'],
            ]);
        }

        $department = $departmentId === null
            ? null
            : Department::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->lockForUpdate()
                ->find($departmentId);
        if ($departmentId !== null && ($department === null || $department->status !== 'active')) {
            throw ValidationException::withMessages([
                'department_id' => ['The selected department is invalid or inactive for this company.'],
            ]);
        }

        if ($department !== null
            && $department->branch_id !== null
            && ($branchId === null || (int) $department->branch_id !== $branchId)) {
            throw ValidationException::withMessages([
                'department_id' => ['The selected department does not belong to the selected branch.'],
            ]);
        }
        if ($department !== null
            && $branchId !== null
            && $department->branch_id === null) {
            throw ValidationException::withMessages([
                'department_id' => ['The selected department does not belong to the selected branch.'],
            ]);
        }

        $section = $sectionId === null
            ? null
            : Section::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->lockForUpdate()
                ->find($sectionId);
        if ($sectionId !== null && ($section === null || $section->status !== 'active')) {
            throw ValidationException::withMessages([
                'section_id' => ['The selected section is invalid or inactive for this company.'],
            ]);
        }
        if ($section !== null
            && ($department === null || (int) $section->department_id !== $departmentId)) {
            throw ValidationException::withMessages([
                'section_id' => ['The selected section does not belong to the selected department.'],
            ]);
        }

        $unit = $unitId === null
            ? null
            : Unit::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->lockForUpdate()
                ->find($unitId);
        if ($unitId !== null && ($unit === null || $unit->status !== 'active')) {
            throw ValidationException::withMessages([
                'unit_id' => ['The selected unit is invalid or inactive for this company.'],
            ]);
        }
        if ($unit !== null && ($section === null || (int) $unit->section_id !== $sectionId)) {
            throw ValidationException::withMessages([
                'unit_id' => ['The selected unit does not belong to the selected section.'],
            ]);
        }

        $job = $jobId === null
            ? null
            : Job::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->lockForUpdate()
                ->find($jobId);
        if ($jobId !== null && ($job === null || $job->status !== 'active')) {
            throw ValidationException::withMessages([
                'job_id' => ['The selected job is invalid or inactive for this company.'],
            ]);
        }
        if ($job !== null
            && $job->unit_id !== null
            && ($unit === null || (int) $job->unit_id !== $unitId)) {
            throw ValidationException::withMessages([
                'job_id' => ['The selected job does not belong to the selected unit.'],
            ]);
        }

        return array_merge($data, [
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'department_id' => $departmentId,
            'section_id' => $sectionId,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function nullableOrganizationId(array $data, string $field): ?int
    {
        if (! array_key_exists($field, $data) || $data[$field] === null) {
            return null;
        }

        $id = filter_var($data[$field], FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        if ($id === false) {
            throw ValidationException::withMessages([
                $field => ['The selected organizational identifier is invalid.'],
            ]);
        }

        return $id;
    }
}
