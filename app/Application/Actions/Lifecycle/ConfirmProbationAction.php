<?php

namespace App\Application\Actions\Lifecycle;

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Context\CompanyContext;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Lifecycle\Enums\ProbationStatus;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use App\Domain\Lifecycle\Models\ProbationRecord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Confirms the employee. The decision (who/when/notes) is recorded on the
 * probation record, and the employee's probation end snapshot is pulled
 * back to the confirmation date when confirmed early so Leave's probation
 * restrictions stop applying immediately.
 */
class ConfirmProbationAction
{
    public function __construct(private readonly ReportAccess $access) {}

    public function execute(ProbationRecord $record, ?string $notes = null): ProbationRecord
    {
        $companyId = app()->bound(CompanyContext::class) ? app(CompanyContext::class)->companyId() : null;
        if ($companyId === null) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        $actorId = auth()->id();
        if ($actorId === null) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        return DB::transaction(function () use ($record, $companyId, $actorId, $notes) {
            $actor = User::withoutGlobalScopes()->lockForUpdate()->findOrFail($actorId);
            $employee = Employee::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->lockForUpdate()
                ->findOrFail($record->employee_id);
            $locked = ProbationRecord::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->lockForUpdate()
                ->findOrFail($record->id);

            if ((int) $locked->employee_id !== (int) $employee->id) {
                throw new AuthorizationException('You do not have permission to perform this action.');
            }

            if (! $this->access->canSeeEmployeeWithinAnyGrantedPermission(
                $actor,
                $companyId,
                ['probation.decide'],
                (int) $employee->id,
                true,
            )) {
                throw new AuthorizationException('You do not have permission to perform this action.');
            }

            Gate::forUser($actor)->authorize('decide', $locked);

            if ($locked->status !== ProbationStatus::Active) {
                throw LifecycleException::probationNotActive();
            }

            $today = now()->toDateString();

            $locked->update([
                'status' => ProbationStatus::Confirmed->value,
                'actual_end_date' => $today,
                'decided_by_user_id' => $actor->id,
                'decided_at' => now(),
                'decision_notes' => $notes,
            ]);

            if ($employee->probation_end_date === null || $employee->probation_end_date->toDateString() > $today) {
                $employee->update(['probation_end_date' => $today]);
            }

            return $locked->fresh();
        });
    }
}
