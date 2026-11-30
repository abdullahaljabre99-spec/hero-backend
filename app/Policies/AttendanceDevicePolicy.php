<?php

namespace App\Policies;

use App\Application\Services\Attendance\AttendanceBranchScopeResolver;
use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Company\Context\CompanyContext;
use App\Domain\Identity\Models\User;

class AttendanceDevicePolicy
{
    public function viewAny(User $user): bool
    {
        $companyId = $this->requestCompanyId();
        if ($companyId === null) {
            return false;
        }

        return app(AttendanceBranchScopeResolver::class)
            ->resolve($user, $companyId, ['attendance.devices.view', 'attendance.devices.manage']) !== null;
    }

    public function view(User $user, AttendanceDevice $device): bool
    {
        return app(AttendanceBranchScopeResolver::class)->allowsDevice(
            $user,
            (int) $device->company_id,
            (int) $device->company_id,
            $device->branch_id !== null ? (int) $device->branch_id : null,
            ['attendance.devices.view', 'attendance.devices.manage'],
        );
    }

    public function create(User $user): bool
    {
        $companyId = $this->requestCompanyId();
        if ($companyId === null) {
            return false;
        }

        return app(AttendanceBranchScopeResolver::class)
            ->resolve($user, $companyId, ['attendance.devices.manage']) !== null;
    }

    public function update(User $user, AttendanceDevice $device): bool
    {
        return app(AttendanceBranchScopeResolver::class)->allowsDevice(
            $user,
            (int) $device->company_id,
            (int) $device->company_id,
            $device->branch_id !== null ? (int) $device->branch_id : null,
            ['attendance.devices.manage'],
        );
    }

    public function delete(User $user, AttendanceDevice $device): bool
    {
        return $this->update($user, $device);
    }

    private function requestCompanyId(): ?int
    {
        if (! app()->bound(CompanyContext::class)) {
            return null;
        }

        return app(CompanyContext::class)->companyId();
    }
}
