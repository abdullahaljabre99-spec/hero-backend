<?php

namespace App\Policies;

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use App\Domain\Notification\Models\Announcement;
use App\Policies\Concerns\EnforcesPayrollScope;

class AnnouncementPolicy
{
    use EnforcesPayrollScope;

    public function viewAny(User $user, Company $company): bool
    {
        return $this->canManagePayroll($user, $company->id, 'announcements.view')
            || $this->canManagePayroll($user, $company->id, 'announcements.manage');
    }

    public function view(User $user, Announcement $announcement): bool
    {
        return $this->canManagePayroll($user, $announcement->company_id, 'announcements.view')
            || $this->canManagePayroll($user, $announcement->company_id, 'announcements.manage');
    }

    public function create(User $user, Company $company): bool
    {
        return $this->canManagePayroll($user, $company->id, 'announcements.manage');
    }
}
