<?php

namespace App\Application\Actions\Lifecycle;

use App\Application\Actions\Employee\TransferEmployeeAction;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Lifecycle\Enums\LifecycleRequestStatus;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use App\Domain\Lifecycle\Models\TransferRequest;
use App\Domain\Lifecycle\Services\LifecycleExecutionGuard;
use App\Domain\Lifecycle\Services\OrganizationHistoryOrderGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Executes an approved transfer on/after its effective date by delegating to
 * the Phase 5 TransferEmployeeAction — the single writer of the append-only
 * organization history — so the employee snapshot and history row are
 * written together and the history row carries the request as its source.
 * Payroll reads the organization AS OF a date from that history
 * (EmployeeOrganizationAsOfService), which is how a mid-period transfer
 * keeps both sides' context without touching any payroll record.
 */
class ExecuteTransferRequestAction
{
    public function __construct(
        private readonly LifecycleExecutionGuard $guard,
        private readonly OrganizationHistoryOrderGuard $historyOrder,
        private readonly TransferEmployeeAction $transfer,
        private readonly CreateTransferRequestAction $validator,
    ) {}

    /**
     * @throws LifecycleException
     */
    public function execute(TransferRequest $request, int $userId): TransferRequest
    {
        $actorId = auth()->id();
        if ($actorId === null || (int) $actorId !== $userId) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        return DB::transaction(function () use ($request, $actorId) {
            User::withoutGlobalScopes()->lockForUpdate()->findOrFail($actorId);

            $locked = TransferRequest::withoutGlobalScopes()
                ->where('company_id', $request->company_id)
                ->lockForUpdate()
                ->findOrFail($request->id);

            $this->guard->assertExecutable($locked);

            $employee = Employee::withoutGlobalScopes()
                ->where('company_id', $locked->company_id)
                ->lockForUpdate()
                ->findOrFail($locked->employee_id);

            if ($employee->status !== 'active') {
                throw LifecycleException::employeeNotActive();
            }

            $changes = ['effective_date' => $locked->effective_date->toDateString(), 'reason' => $locked->reason];

            foreach (TransferRequest::DIMENSIONS as $dimension) {
                $new = $locked->{"new_{$dimension}_id"};

                if ($new === null) {
                    continue;
                }

                if ($employee->{$dimension.'_id'} !== $locked->{"previous_{$dimension}_id"}) {
                    throw LifecycleException::transferEmployeeChanged($dimension);
                }

                $changes["{$dimension}_id"] = $new;
            }

            if (isset($changes['manager_id'])) {
                $this->validator->assertManagerValid($employee, $changes['manager_id']);
            }

            $this->historyOrder->assertNotBeforeLatest($employee, $changes['effective_date']);

            $this->transfer->execute($employee, $changes, $locked);

            $locked->update([
                'status' => LifecycleRequestStatus::Executed->value,
                'executed_by_user_id' => $actorId,
                'executed_at' => now(),
            ]);

            return $locked->fresh();
        });
    }
}
