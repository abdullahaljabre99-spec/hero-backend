<?php

namespace App\Domain\Attendance\Printing\Services;

use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Domain\Attendance\Printing\Models\AttendancePrinter;
use App\Domain\Company\Concerns\CompanyScope;

/**
 * Chooses the target printer for a movement: the active printer bound to the movement's device,
 * else the active printer bound to its branch, else the company's default printer. Always limited
 * to the movement's own company.
 */
class PrinterResolver
{
    public function resolve(AttendanceRawMovement $movement): ?AttendancePrinter
    {
        $base = fn () => AttendancePrinter::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $movement->company_id)
            ->where('status', AttendancePrinter::STATUS_ACTIVE)
            ->orderBy('id');

        if ($movement->device_id !== null) {
            $printer = $base()->where('device_id', $movement->device_id)->first();
            if ($printer !== null) {
                return $printer;
            }
        }

        $branchId = $movement->branch_id;
        if ($branchId === null && $movement->device_id !== null) {
            $branchId = AttendanceDevice::query()
                ->withoutGlobalScope(CompanyScope::class)
                ->where('company_id', $movement->company_id)
                ->whereKey($movement->device_id)
                ->value('branch_id');
        }

        if ($branchId !== null) {
            $printer = $base()->whereNull('device_id')->where('branch_id', $branchId)->first();
            if ($printer !== null) {
                return $printer;
            }
        }

        return $base()->whereNull('device_id')->where('is_default', true)->first();
    }
}
