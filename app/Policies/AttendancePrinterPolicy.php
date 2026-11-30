<?php

namespace App\Policies;

use App\Application\Services\Attendance\AttendanceBranchScopeResolver;
use App\Domain\Attendance\Printing\Models\AttendancePrinter;
use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;

class AttendancePrinterPolicy
{
    public function viewAny(User $user, Company $company): bool
    {
        return app(AttendanceBranchScopeResolver::class)
            ->resolve($user, (int) $company->id, ['attendance.printers.view', 'attendance.printers.manage']) !== null;
    }

    public function view(User $user, AttendancePrinter $printer): bool
    {
        return app(AttendanceBranchScopeResolver::class)->allowsPrinter(
            $user,
            $printer,
            ['attendance.printers.view', 'attendance.printers.manage'],
        );
    }

    public function create(User $user, Company $company): bool
    {
        return app(AttendanceBranchScopeResolver::class)
            ->resolve($user, (int) $company->id, ['attendance.printers.manage']) !== null;
    }

    public function update(User $user, AttendancePrinter $printer): bool
    {
        return app(AttendanceBranchScopeResolver::class)
            ->allowsPrinter($user, $printer, ['attendance.printers.manage']);
    }

    public function delete(User $user, AttendancePrinter $printer): bool
    {
        return app(AttendanceBranchScopeResolver::class)
            ->allowsPrinter($user, $printer, ['attendance.printers.manage']);
    }
}
