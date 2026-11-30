<?php

namespace App\Domain\Lifecycle\Services;

use App\Domain\Employee\Models\Employee;
use App\Domain\Employee\Models\EmployeeOrganizationHistory;
use App\Domain\Lifecycle\Exceptions\LifecycleException;

/**
 * An effective-dated organizational change may not be recorded BEFORE an
 * already-recorded change: the append-only history is replayed in date
 * order (EmployeeOrganizationAsOfService), so a back-dated row would
 * rewrite what the earlier rows imply.
 */
class OrganizationHistoryOrderGuard
{
    /**
     * @throws LifecycleException
     */
    public function assertNotBeforeLatest(Employee $employee, string $effectiveDate): void
    {
        $latest = EmployeeOrganizationHistory::withoutGlobalScopes()
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->max('effective_date');

        if ($latest !== null && $effectiveDate < substr((string) $latest, 0, 10)) {
            throw LifecycleException::organizationHistoryOutOfOrder($employee->id);
        }
    }
}
