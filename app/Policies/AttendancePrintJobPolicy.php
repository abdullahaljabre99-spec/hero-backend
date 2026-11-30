<?php

namespace App\Policies;

use App\Application\Services\Attendance\AttendanceBranchScopeResolver;
use App\Domain\Attendance\Printing\Models\AttendancePrintJob;
use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;

class AttendancePrintJobPolicy
{
    public function viewAny(User $user, Company $company): bool
    {
        return app(AttendanceBranchScopeResolver::class)
            ->resolve($user, (int) $company->id, ['attendance.print_jobs.view']) !== null;
    }

    public function view(User $user, AttendancePrintJob $job): bool
    {
        return app(AttendanceBranchScopeResolver::class)
            ->allowsPrintJob($user, $job, ['attendance.print_jobs.view']);
    }

    public function retry(User $user, AttendancePrintJob $job): bool
    {
        return app(AttendanceBranchScopeResolver::class)
            ->allowsPrintJob($user, $job, ['attendance.print_jobs.retry']);
    }

    public function cancel(User $user, AttendancePrintJob $job): bool
    {
        return app(AttendanceBranchScopeResolver::class)
            ->allowsPrintJob($user, $job, ['attendance.print_jobs.retry']);
    }
}
