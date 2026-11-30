<?php

namespace App\Policies;

use App\Domain\Identity\Models\User;
use App\Domain\Workflow\Models\WorkflowDefinition;
use App\Policies\Concerns\EnforcesIdentityScope;
use App\Policies\Concerns\EnforcesOperationPermissions;

/** Approval-matrix definitions are administrative data: reading needs `workflow.definitions.view` or `.manage`. */
class WorkflowDefinitionPolicy
{
    use EnforcesIdentityScope, EnforcesOperationPermissions;

    public function viewAny(User $user): bool
    {
        return $this->canOperate($user, ['workflow.definitions.view', 'workflow.definitions.manage']);
    }

    public function view(User $user, WorkflowDefinition $definition): bool
    {
        return $this->canOperate($user, ['workflow.definitions.view', 'workflow.definitions.manage'], $definition->company_id);
    }

    public function create(User $user): bool
    {
        return $this->canOperate($user, 'workflow.definitions.manage');
    }

    public function update(User $user, WorkflowDefinition $definition): bool
    {
        return $this->canOperate($user, 'workflow.definitions.manage', $definition->company_id);
    }

    public function delete(User $user, WorkflowDefinition $definition): bool
    {
        return $this->canOperate($user, 'workflow.definitions.manage', $definition->company_id);
    }
}
