<?php

namespace App\Policies;

use App\Domain\Identity\Models\User;
use App\Policies\Concerns\EnforcesOperationPermissions;

/** Overtime rules decide how pay-relevant hours are computed: viewing and changing are separate. */
class OvertimeRulePolicy
{
    use EnforcesOperationPermissions;

    public function view(User $user, mixed $rule = null): bool
    {
        return $this->canOperate($user, ['overtime.rules.view', 'overtime.rules.manage'], is_object($rule) ? $rule->company_id : null);
    }

    public function update(User $user, mixed $rule = null): bool
    {
        return $this->canOperate($user, 'overtime.rules.manage', is_object($rule) ? $rule->company_id : null);
    }
}
