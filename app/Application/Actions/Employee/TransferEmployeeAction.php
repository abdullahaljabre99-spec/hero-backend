<?php

namespace App\Application\Actions\Employee;

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Employee\Models\Employee;
use App\Domain\Employee\Models\EmployeeOrganizationHistory;
use App\Domain\Identity\Models\User;
use App\Domain\Lifecycle\Models\Promotion;
use App\Domain\Lifecycle\Models\TransferRequest;
use App\Domain\Lifecycle\Services\LifecycleExecutionGuard;
use App\Domain\Organization\Models\Branch;
use App\Domain\Organization\Models\Department;
use App\Domain\Organization\Models\Job;
use App\Domain\Organization\Models\Section;
use App\Domain\Organization\Models\Unit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Implements the mandatory Phase 5 organizational-history rule
 * (docs/DATABASE.md §7, docs/WORKFLOWS.md §6): a transfer must write a
 * new, append-only history row capturing previous/new values AND update
 * the employee's current snapshot — never one without the other, and
 * never by silently overwriting/deleting a prior history row.
 *
 * This is Employee Core's history FOUNDATION only, per the explicit
 * Phase 5 scope boundary (docs/CLAUDE.md §12/§18, the Phase 5 prompt
 * §5/§10): it does not implement the future Transfer module's approval
 * workflow, effective-date scheduling of a not-yet-effective transfer, or
 * any business rule about WHEN a transfer is permitted. It applies a
 * transfer immediately and records it; workflow-gated transfers with
 * their own approval chain are Phase 12 scope.
 */
class TransferEmployeeAction
{
    /**
     * @param  array{
     *     branch_id?: int|null,
     *     department_id?: int|null,
     *     section_id?: int|null,
     *     unit_id?: int|null,
     *     job_id?: int|null,
     *     manager_id?: int|null,
     *     effective_date: string,
     *     reason?: string|null,
     * }  $changes
     */
    public function execute(
        Employee $employee,
        array $changes,
        TransferRequest|Promotion|null $sourceOperation = null,
    ): Employee {
        $actorId = auth()->id();
        if ($actorId === null) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        $employeeId = (int) $employee->id;
        $companyId = (int) $employee->company_id;

        return DB::transaction(function () use ($employeeId, $companyId, $changes, $sourceOperation, $actorId) {
            $actor = User::withoutGlobalScopes()
                ->lockForUpdate()
                ->findOrFail($actorId);

            if ($actor->company_id === null || (int) $actor->company_id !== $companyId) {
                throw new AuthorizationException('You do not have permission to perform this action.');
            }

            $lockedOperation = null;
            $operationPermission = null;
            $sourceOperationId = null;
            $sourceOperationType = null;

            if ($sourceOperation instanceof TransferRequest) {
                $lockedOperation = TransferRequest::withoutGlobalScopes()
                    ->where('company_id', $companyId)
                    ->lockForUpdate()
                    ->findOrFail($sourceOperation->id);
                $operationPermission = 'transfers.execute';
                $sourceOperationType = 'transfer_request';
            } elseif ($sourceOperation instanceof Promotion) {
                $lockedOperation = Promotion::withoutGlobalScopes()
                    ->where('company_id', $companyId)
                    ->lockForUpdate()
                    ->findOrFail($sourceOperation->id);
                $operationPermission = 'promotions.execute';
                $sourceOperationType = 'promotion';
            }

            if ($sourceOperation !== null && $lockedOperation === null) {
                throw new AuthorizationException('You do not have permission to perform this action.');
            }

            $reportAccess = app(ReportAccess::class);
            $lockedEmployee = Employee::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->lockForUpdate()
                ->findOrFail($employeeId);

            if ($lockedOperation !== null) {
                if ($operationPermission === null
                    || (int) $lockedOperation->employee_id !== $employeeId) {
                    throw new AuthorizationException('You do not have permission to perform this action.');
                }

                app(LifecycleExecutionGuard::class)->assertExecutable($lockedOperation);
                Gate::forUser($actor)->authorize('execute', $lockedOperation);

                if (! $reportAccess->canSeeEmployeeWithinAnyGrantedPermission(
                    $actor,
                    $companyId,
                    [$operationPermission],
                    $employeeId,
                )) {
                    throw new AuthorizationException('You do not have permission to perform this action.');
                }

                $sourceOperationId = (int) $lockedOperation->id;
            } else {
                Gate::forUser($actor)->authorize('transfer', $lockedEmployee);
                if (! $reportAccess->canSeeEmployeeWithinAnyGrantedPermission(
                    $actor,
                    $companyId,
                    ['employees.transfer'],
                    $employeeId,
                )) {
                    throw new AuthorizationException('You do not have permission to perform this action.');
                }
            }

            $organization = [];
            $hasOrganizationChange = false;
            foreach (['branch_id', 'department_id', 'section_id', 'unit_id', 'job_id', 'manager_id'] as $field) {
                $value = array_key_exists($field, $changes)
                    ? $changes[$field]
                    : $lockedEmployee->getAttribute($field);
                $organization[$field] = $value === null ? null : (int) $value;

                $current = $lockedEmployee->getAttribute($field);
                $current = $current === null ? null : (int) $current;
                if ($organization[$field] !== $current) {
                    $hasOrganizationChange = true;
                }
            }

            if (! $hasOrganizationChange) {
                throw ValidationException::withMessages([
                    'branch_id' => "At least one organizational value must differ from the employee's current organization.",
                ]);
            }

            $this->assertOrganizationTargetsBelongToCompany($companyId, $organization, array_keys($changes));

            if (! $reportAccess->canAccessOrganizationDestination(
                $actor,
                $companyId,
                $operationPermission ?? 'employees.transfer',
                $organization,
            )) {
                throw new AuthorizationException('You do not have permission to perform this action.');
            }

            EmployeeOrganizationHistory::create([
                'company_id' => $lockedEmployee->company_id,
                'employee_id' => $lockedEmployee->id,
                'previous_branch_id' => $lockedEmployee->branch_id,
                'new_branch_id' => $organization['branch_id'],
                'previous_department_id' => $lockedEmployee->department_id,
                'new_department_id' => $organization['department_id'],
                'previous_section_id' => $lockedEmployee->section_id,
                'new_section_id' => $organization['section_id'],
                'previous_unit_id' => $lockedEmployee->unit_id,
                'new_unit_id' => $organization['unit_id'],
                'previous_job_id' => $lockedEmployee->job_id,
                'new_job_id' => $organization['job_id'],
                'previous_manager_id' => $lockedEmployee->manager_id,
                'new_manager_id' => $organization['manager_id'],
                'effective_date' => $changes['effective_date'],
                'reason' => $changes['reason'] ?? null,
                'actor_user_id' => $actor->id,
                'source_operation_id' => $sourceOperationId,
                'source_operation_type' => $sourceOperationType,
            ]);

            $lockedEmployee->update($organization);

            return $lockedEmployee->fresh();
        });
    }

    /**
     * @param  array<string, int|null>  $organization
     * @param  list<string>  $providedFields
     */
    private function assertOrganizationTargetsBelongToCompany(
        int $companyId,
        array $organization,
        array $providedFields,
    ): void {
        foreach ([
            'branch_id' => Branch::class,
            'department_id' => Department::class,
            'section_id' => Section::class,
            'unit_id' => Unit::class,
            'job_id' => Job::class,
            'manager_id' => Employee::class,
        ] as $field => $model) {
            if (! in_array($field, $providedFields, true)) {
                continue;
            }

            $targetId = $organization[$field];
            if ($targetId !== null
                && ! $model::withoutGlobalScopes()
                    ->where('company_id', $companyId)
                    ->whereKey($targetId)
                    ->exists()) {
                throw ValidationException::withMessages([
                    $field => ['The selected value is invalid for this company.'],
                ]);
            }
        }

        if (array_intersect(
            ['branch_id', 'department_id', 'section_id', 'unit_id', 'job_id'],
            $providedFields,
        ) === []) {
            return;
        }

        $department = $organization['department_id'] === null
            ? null
            : Department::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->findOrFail($organization['department_id']);
        if ($department !== null
            && $department->branch_id !== null
            && ($organization['branch_id'] === null
                || (int) $department->branch_id !== $organization['branch_id'])) {
            throw ValidationException::withMessages([
                'department_id' => ['The selected department does not belong to the selected branch.'],
            ]);
        }

        $section = $organization['section_id'] === null
            ? null
            : Section::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->findOrFail($organization['section_id']);
        if ($section !== null
            && ($organization['department_id'] === null
                || (int) $section->department_id !== $organization['department_id'])) {
            throw ValidationException::withMessages([
                'section_id' => ['The selected section does not belong to the selected department.'],
            ]);
        }

        $unit = $organization['unit_id'] === null
            ? null
            : Unit::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->findOrFail($organization['unit_id']);
        if ($unit !== null
            && ($organization['section_id'] === null
                || (int) $unit->section_id !== $organization['section_id'])) {
            throw ValidationException::withMessages([
                'unit_id' => ['The selected unit does not belong to the selected section.'],
            ]);
        }

        $job = $organization['job_id'] === null
            ? null
            : Job::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->findOrFail($organization['job_id']);
        if ($job !== null
            && $job->unit_id !== null
            && ($organization['unit_id'] === null
                || (int) $job->unit_id !== $organization['unit_id'])) {
            throw ValidationException::withMessages([
                'job_id' => ['The selected job does not belong to the selected unit.'],
            ]);
        }
    }
}
