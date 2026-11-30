<?php

namespace App\Application\Services\Tenancy;

use App\Domain\Identity\Models\User;

/**
 * The route-level answer to "may this user enter this company context?"
 * Platform identity access can enter the context for platform operations,
 * but resource policies (including payroll) must still authorize the operation
 * within its own company scope.
 */
final class CompanyAccessGuard
{
    public function allows(User $user, int $companyId): bool
    {
        return $user->company_id === $companyId || $this->isPlatformUser($user);
    }

    public function isPlatformUser(User $user): bool
    {
        return $user->hasPermission('platform.identity.manage');
    }
}
