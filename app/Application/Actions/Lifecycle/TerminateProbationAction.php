<?php

namespace App\Application\Actions\Lifecycle;

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Context\CompanyContext;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Lifecycle\Enums\ProbationStatus;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use App\Domain\Lifecycle\Models\ProbationRecord;
use App\Domain\Lifecycle\Services\LifecycleSettingService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The permitted termination path during probation. It is gated by the
 * company policy flag `allow_probation_termination`, records the decision
 * on the probation record and sets the employee's termination snapshot.
 * It deliberately computes nothing legal or financial (notice, end-of-
 * service, final settlement): the Termination/Exit phase owns that
 * (ADR-38). No country-specific rule is encoded.
 */
class TerminateProbationAction
{
    public function __construct(
        private readonly LifecycleSettingService $settings,
        private readonly ReportAccess $access,
    ) {}

    public function execute(ProbationRecord $record, string $effectiveDate, ?string $notes = null): ProbationRecord
    {
        $companyId = app()->bound(CompanyContext::class) ? app(CompanyContext::class)->companyId() : null;
        if ($companyId === null) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        $actorId = auth()->id();
        if ($actorId === null) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        return DB::transaction(function () use ($record, $companyId, $actorId, $effectiveDate, $notes) {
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

            if (! $this->settings->forCompany($companyId)->allow_probation_termination) {
                throw LifecycleException::probationTerminationNotAllowed();
            }

            if ($locked->status !== ProbationStatus::Active) {
                throw LifecycleException::probationNotActive();
            }

            if ($effectiveDate < $locked->start_date->toDateString()) {
                throw LifecycleException::probationInvalidDates();
            }

            $locked->update([
                'status' => ProbationStatus::Terminated->value,
                'actual_end_date' => $effectiveDate,
                'termination_effective_date' => $effectiveDate,
                'decided_by_user_id' => $actor->id,
                'decided_at' => now(),
                'decision_notes' => $notes,
            ]);

            $employee->update(['status' => 'terminated', 'termination_date' => $effectiveDate]);

            return $locked->fresh();
        });
    }
}
