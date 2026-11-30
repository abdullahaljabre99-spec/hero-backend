<?php

namespace App\Application\Actions\Lifecycle;

use App\Domain\Employee\Models\Employee;
use App\Domain\Lifecycle\Enums\LifecycleRequestStatus;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use App\Domain\Lifecycle\Models\TransferRequest;
use App\Domain\Organization\Models\Branch;
use App\Domain\Organization\Models\Department;
use App\Domain\Organization\Models\Job;
use App\Domain\Organization\Models\Section;
use Illuminate\Support\Facades\DB;

/**
 * Creates an approval-gated, effective-dated transfer request covering the
 * dimensions in docs/WORKFLOWS.md §15: branch, department, section, job and
 * manager. An absent/null `new_*` means "unchanged". The employee's current
 * values are snapshotted as `previous_*` so a conflicting organizational
 * change made before execution is detected (CLAUDE.md §42).
 */
class CreateTransferRequestAction
{
    private const MODELS = [
        'branch' => Branch::class,
        'department' => Department::class,
        'section' => Section::class,
        'job' => Job::class,
        'manager' => Employee::class,
    ];

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws LifecycleException
     */
    public function execute(Employee $employee, array $data, int $userId): TransferRequest
    {
        return DB::transaction(function () use ($employee, $data, $userId) {
            $locked = Employee::withoutGlobalScopes()
                ->where('company_id', $employee->company_id)
                ->lockForUpdate()
                ->findOrFail($employee->id);

            if ($locked->status !== 'active') {
                throw LifecycleException::employeeNotActive();
            }

            $attributes = [];
            $changes = 0;

            foreach (self::MODELS as $dimension => $model) {
                $attributes["previous_{$dimension}_id"] = $locked->{$dimension.'_id'};
                $new = $data["new_{$dimension}_id"] ?? null;

                if ($new === null) {
                    $attributes["new_{$dimension}_id"] = null;

                    continue;
                }

                if (! $model::withoutGlobalScopes()->where('company_id', $locked->company_id)->whereKey($new)->exists()) {
                    throw LifecycleException::crossCompanyMismatch();
                }

                if ((int) $new === (int) $locked->{$dimension.'_id'}) {
                    // Naming the current value is a no-op, not a change.
                    $attributes["new_{$dimension}_id"] = null;

                    continue;
                }

                $attributes["new_{$dimension}_id"] = (int) $new;
                $changes++;
            }

            if ($changes === 0) {
                throw LifecycleException::transferNoChanges();
            }

            if ($attributes['new_manager_id'] !== null) {
                $this->assertManagerValid($locked, $attributes['new_manager_id']);
            }

            return TransferRequest::create($attributes + [
                'company_id' => $locked->company_id,
                'employee_id' => $locked->id,
                'effective_date' => $data['effective_date'],
                'reason' => $data['reason'],
                'status' => LifecycleRequestStatus::Draft->value,
                'created_by_user_id' => $userId,
            ])->fresh();
        });
    }

    /**
     * @throws LifecycleException
     */
    public function assertManagerValid(Employee $employee, int $managerId): void
    {
        if ($managerId === $employee->id) {
            throw LifecycleException::transferSelfManager();
        }

        $cursor = $managerId;
        $guard = 0;

        while ($cursor !== null && $guard++ < 50) {
            if ($cursor === $employee->id) {
                throw LifecycleException::transferManagerCycle();
            }

            $cursor = Employee::withoutGlobalScopes()
                ->where('company_id', $employee->company_id)
                ->whereKey($cursor)
                ->value('manager_id');
        }
    }
}
