<?php

namespace App\Application\Context;

use App\Domain\Employee\Models\Employee;

/**
 * "Who is acting for themselves" — resolved exclusively from the authenticated
 * user (never from client input): the company, the employee record and the user
 * are all derived server-side. Every self-service query scopes by these values.
 */
final class SelfServiceContext
{
    public function __construct(
        public readonly int $userId,
        public readonly int $companyId,
        public readonly Employee $employee,
    ) {}

    public function employeeId(): int
    {
        return (int) $this->employee->id;
    }
}
