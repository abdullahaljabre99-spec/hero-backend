<?php

namespace App\Application\Actions\Lifecycle;

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Context\CompanyContext;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Lifecycle\Enums\ProbationStatus;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use App\Domain\Lifecycle\Models\ProbationRecord;
use App\Domain\Lifecycle\Services\LifecycleSettingService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Opens a probation period. The duration is NEVER hard-coded: the end date
 * is either supplied or derived from the company's configured default
 * duration; with neither, the request is refused. The employees.probation_*
 * snapshot (read by Leave eligibility) is kept in sync in the same
 * transaction.
 */
class StartProbationAction
{
    public function __construct(
        private readonly LifecycleSettingService $settings,
        private readonly ReportAccess $access,
    ) {}

    /**
     * @throws LifecycleException
     */
    public function execute(Employee $employee, string $startDate, ?string $plannedEndDate): ProbationRecord
    {
        $companyId = app()->bound(CompanyContext::class) ? app(CompanyContext::class)->companyId() : null;
        if ($companyId === null) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        $actorId = auth()->id();
        if ($actorId === null) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        $company = Company::query()->findOrFail($companyId);

        return DB::transaction(function () use ($employee, $startDate, $plannedEndDate, $companyId, $company, $actorId) {
            $actor = User::withoutGlobalScopes()->lockForUpdate()->findOrFail($actorId);
            $locked = Employee::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->lockForUpdate()
                ->findOrFail($employee->id);

            if (! $this->access->canSeeEmployeeWithinAnyGrantedPermission(
                $actor,
                $companyId,
                ['probation.manage'],
                (int) $locked->id,
                true,
            )) {
                throw new AuthorizationException('You do not have permission to perform this action.');
            }

            Gate::forUser($actor)->authorize('start', [ProbationRecord::class, $company, $locked]);

            if ($locked->status !== 'active') {
                throw LifecycleException::employeeNotActive();
            }

            if (ProbationRecord::forCompany($locked->company_id)
                ->where('employee_id', $locked->id)
                ->where('status', ProbationStatus::Active->value)
                ->exists()) {
                throw LifecycleException::probationAlreadyActive();
            }

            if ($plannedEndDate === null) {
                $days = $this->settings->forCompany($locked->company_id)->probation_default_duration_days;

                if ($days === null) {
                    throw LifecycleException::probationEndRequired();
                }

                $plannedEndDate = CarbonImmutable::parse($startDate)->addDays((int) $days)->toDateString();
            }

            if ($plannedEndDate <= $startDate) {
                throw LifecycleException::probationInvalidDates();
            }

            $record = ProbationRecord::create([
                'company_id' => $locked->company_id,
                'employee_id' => $locked->id,
                'start_date' => $startDate,
                'planned_end_date' => $plannedEndDate,
                'status' => ProbationStatus::Active->value,
                'created_by_user_id' => $actor->id,
            ]);

            $locked->update([
                'probation_start_date' => $startDate,
                'probation_end_date' => $plannedEndDate,
            ]);

            return $record->fresh();
        });
    }
}
