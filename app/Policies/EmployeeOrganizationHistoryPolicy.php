<?php

namespace App\Policies;

use App\Domain\Identity\Models\User;
use App\Policies\Concerns\EnforcesOperationPermissions;

class EmployeeOrganizationHistoryPolicy
{
    use EnforcesOperationPermissions;

    public function viewAny(User $user): bool
    {
        return $this->canOperate($user, ['employees.organization_history.view', 'employees.view'], null, false);
    }

    public function view(User $user, mixed $record = null): bool
    {
        return $this->canOperate($user, ['employees.organization_history.view', 'employees.view'], $record?->company_id, false);
    }

    public function create(User $user): bool
    {
        return false; // history rows are written only by TransferEmployeeAction
    }

    public function update(User $user, mixed $record = null): bool
    {
        return false;
    }

    public function delete(User $user, mixed $record = null): bool
    {
        return false;
    }
}
