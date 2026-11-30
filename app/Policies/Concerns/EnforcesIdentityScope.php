<?php

namespace App\Policies\Concerns;

use App\Domain\Identity\Models\User;

/**
 * Central place for the Identity & Access authorization rule, so it is not
 * scattered across every policy. The rule:
 *
 * - Platform-level actions (company_id === null) require the acting user to
 *   hold the platform-wide `platform.identity.manage` permission.
 * - Company-scoped actions require the acting user to belong to that same
 *   company AND hold the given permission within that company — OR hold
 *   `platform.identity.manage` (platform admins can always act).
 *
 * This is the concrete anti-escalation/cross-tenant rule for Identity &
 * Access: a company-scoped user can never satisfy the platform branch, so
 * they can never grant/manage platform roles, and the company branch's
 * `$user->company_id === $companyId` check makes cross-company action
 * impossible regardless of guessed/manipulated IDs.
 */
trait EnforcesIdentityScope
{
    protected function canManageIdentity(User $user, ?int $companyId, string $permission): bool
    {
        if ($user->hasPermission('platform.identity.manage')) {
            return true;
        }

        if ($companyId === null) {
            return false;
        }

        return $user->company_id === $companyId
            && $user->hasPermission($permission, $companyId);
    }
}
