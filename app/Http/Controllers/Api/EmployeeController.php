<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Employee\CreateEmployeeAction;
use App\Application\Actions\Employee\ImportEmployeesAction;
use App\Application\Actions\Employee\TransferEmployeeAction;
use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Http\Controllers\Controller;
use App\Http\Requests\Employee\StoreEmployeeRequest;
use App\Http\Requests\Employee\ImportEmployeesRequest;
use App\Http\Requests\Employee\TransferEmployeeRequest;
use App\Http\Requests\Employee\UpdateEmployeeRequest;
use App\Http\Resources\EmployeeDetailResource;
use App\Http\Resources\EmployeeResource;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Employee lookups are explicitly constrained by company and the
 * permission's resolved data scope before records are loaded.
 *
 * No destroy() method: employees are historical/audit-bearing HR records
 * (docs/DATABASE.md §44, ADR-6) and must never be hard-deleted or
 * soft-deleted through a generic CRUD endpoint. Off-boarding is the
 * Termination & Final Settlement module's responsibility (Phase 13) —
 * out of Phase 5 scope. This is a deliberate omission, not an oversight.
 */
class EmployeeController extends Controller
{
    public function index(Company $company, ReportAccess $access)
    {
        $this->authorize('viewAny', Employee::class);

        $employees = $this->employeesInScope(request()->user(), $company, 'employees.view', $access);

        return EmployeeResource::collection(
            $employees->paginate()
        );
    }

    public function store(
        StoreEmployeeRequest $request,
        Company $company,
        CreateEmployeeAction $action,
        ReportAccess $access
    ) {
        $this->authorize('create', Employee::class);

        $data = $request->validated();
        $this->assertManagerAssignment($request->user(), $company, $data, $access);
        $this->assertOrganizationScope($request->user(), $company, 'employees.create', $data, $access);
        $this->authorizeSensitiveFields($data, null, $company, $request->user(), $access);

        $employee = $action->execute($company, $data, $request->user(), $access);

        return EmployeeResource::make($employee)->response()->setStatusCode(201);
    }

    public function import(
        ImportEmployeesRequest $request,
        Company $company,
        ImportEmployeesAction $action
    ) {
        $this->authorize('create', Employee::class);
        $result = $action->execute(
            $company,
            $request->file('file'),
            $request->user(),
        );

        return response()->json(['data' => $result]);
    }

    /** @param  array<string, mixed>  $data */
    private function assertManagerAssignment(
        User $user,
        Company $company,
        array $data,
        ReportAccess $access
    ): void {
        $scope = $access->scopeFor($user, $company->id, 'employees.create');
        $managerEmployeeId = $scope->managerEmployeeId();

        if ($managerEmployeeId === null) {
            return;
        }

        if ($user->employee_id === null
            || (int) $user->employee_id !== $managerEmployeeId
            || ! array_key_exists('manager_id', $data)
            || $data['manager_id'] === null
            || (int) $data['manager_id'] !== $managerEmployeeId) {
            throw ValidationException::withMessages([
                'manager_id' => ['The selected manager must be your linked employee record.'],
            ]);
        }
    }

    public function show(Company $company, int $employee, ReportAccess $access)
    {
        $employee = $this->employeesInScope(request()->user(), $company, 'employees.view', $access)
            ->findOrFail($employee);

        $this->authorize('view', $employee);

        return EmployeeDetailResource::make($employee);
    }

    public function update(
        UpdateEmployeeRequest $request,
        Company $company,
        int $employee,
        ReportAccess $access
    ) {
        $employee = $this->employeesInScope($request->user(), $company, 'employees.update', $access)
            ->findOrFail($employee);

        $this->authorize('update', $employee);

        $data = $request->validated();
        $this->authorizeSensitiveFields($data, $employee, $company, $request->user(), $access);

        $employee->update($data);

        return EmployeeDetailResource::make($employee->fresh());
    }

    /**
     * The only path by which current-organization fields (branch/
     * department/section/unit/job/manager) may change — see
     * TransferEmployeeAction and the note on UpdateEmployeeRequest.
     */
    public function transfer(
        TransferEmployeeRequest $request,
        Company $company,
        int $employee,
        TransferEmployeeAction $action,
        ReportAccess $access
    ) {
        $employee = $this->employeesInScope($request->user(), $company, 'employees.transfer', $access)
            ->findOrFail($employee);

        $this->authorize('transfer', $employee);

        $data = $request->validated();
        if (! $access->canAccessOrganizationDestination(
            $request->user(),
            (int) $company->id,
            'employees.transfer',
            array_merge([
                'branch_id' => $employee->branch_id,
                'department_id' => $employee->department_id,
                'section_id' => $employee->section_id,
            ], $data),
        )) {
            throw new AuthorizationException;
        }

        $employee = $action->execute($employee, $data);

        return EmployeeResource::make($employee);
    }

    /**
     * Pay fields and the termination date are separate, higher-privilege operations: sending them
     * requires their own permission regardless of `employees.create` / `employees.update`.
     *
     * @param  array<string, mixed>  $data
     */
    private function authorizeSensitiveFields(
        array $data,
        ?Employee $employee,
        Company $company,
        User $user,
        ReportAccess $access
    ): void {
        if (array_key_exists('current_salary', $data) || array_key_exists('salary_currency', $data)) {
            $this->authorize('managePay', $employee ?? Employee::class);
            if ($employee === null) {
                $this->assertOrganizationScope($user, $company, 'employees.pay.manage', $data, $access);
            }
        }

        if (array_key_exists('termination_date', $data)) {
            $this->authorize('manageLifecycle', $employee ?? Employee::class);
            if ($employee === null) {
                $this->assertOrganizationScope($user, $company, 'employees.lifecycle.manage', $data, $access);
            }
        }
    }

    private function employeesInScope(User $user, Company $company, string $permission, ReportAccess $access): Builder
    {
        if (! $access->can($user, $company->id, $permission)
            || ! $access->hasScope($user, $company->id, $permission)) {
            throw new AuthorizationException;
        }

        $scope = $access->scopeFor($user, $company->id, $permission);
        $query = Employee::query()->where('company_id', $company->id);
        $scope->constrain($query->getQuery());

        return $query;
    }

    /**
     * @param  array<string, mixed>  $organization
     */
    private function assertOrganizationScope(
        User $user,
        Company $company,
        string $permission,
        array $organization,
        ReportAccess $access
    ): void {
        if (! $access->hasScope($user, (int) $company->id, $permission)
            || ! $access->canAccessEmployeeCreationDestination(
                $user,
                (int) $company->id,
                $permission,
                $organization,
            )) {
            throw new AuthorizationException;
        }
    }
}
