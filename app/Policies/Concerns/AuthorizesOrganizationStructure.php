<?php

namespace App\Policies\Concerns;

use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Operation-level authorization shared by the five organization-structure policies (branches,
 * departments, sections, units, jobs). View / create / update / delete are separate permissions;
 * company membership alone grants nothing.
 */
trait AuthorizesOrganizationStructure
{
    use EnforcesOperationPermissions;

    public function viewAny(User $user): bool
    {
        return $this->canOperate($user, 'organization.view');
    }

    public function view(User $user, ?Model $record = null): bool
    {
        return $this->canOperate($user, 'organization.view', $record?->company_id);
    }

    public function create(User $user): bool
    {
        return $this->canOperate($user, 'organization.create');
    }

    public function update(User $user, ?Model $record = null): bool
    {
        return $this->canOperate($user, 'organization.update', $record?->company_id);
    }

    public function delete(User $user, ?Model $record = null): bool
    {
        return $this->canOperate($user, 'organization.delete', $record?->company_id);
    }
}
