<?php

namespace App\Providers;

use App\Application\Services\Attendance\AttendanceBranchScopeResolver;
use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Domain\Attendance\Printing\Models\AttendancePrinter;
use App\Domain\Attendance\Printing\Models\AttendancePrintJob;
use App\Domain\Attendance\Printing\Services\PrinterDriverRegistry;
use App\Domain\Identity\Models\User;
use App\Events\AttendanceRawMovementRecorded;
use App\Listeners\QueuePunchReceiptPrint;
use App\Listeners\RecalculateDailyAttendance;
use App\Policies\AttendancePrinterPolicy;
use App\Policies\AttendancePrintJobPolicy;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use LogicException;

/**
 * Wiring for device ingestion and punch-receipt printing, kept out of AppServiceProvider so no
 * earlier-phase provider changes (same approach as ReportingServiceProvider).
 */
class AttendancePrintingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PrinterDriverRegistry::class);
    }

    public function boot(): void
    {
        Gate::policy(AttendancePrinter::class, AttendancePrinterPolicy::class);
        Gate::policy(AttendancePrintJob::class, AttendancePrintJobPolicy::class);

        Gate::define('attendance.devices.issue_ingest_token', function (User $user, AttendanceDevice $device): bool {
            return app(AttendanceBranchScopeResolver::class)->allowsDevice(
                $user,
                (int) $device->company_id,
                (int) $device->company_id,
                $device->branch_id !== null ? (int) $device->branch_id : null,
                ['attendance.devices.ingest_token'],
            );
        });

        Event::listen(AttendanceRawMovementRecorded::class, RecalculateDailyAttendance::class);
        Event::listen(AttendanceRawMovementRecorded::class, QueuePunchReceiptPrint::class);

        $this->guardRawMovementImmutability();
    }

    /**
     * docs/CLAUDE.md §12: the original movement is never overwritten or deleted. The only
     * lifecycle change the existing code makes is the `status` marker (received/processed/ignored);
     * every other column is locked at the model level, not just by the absence of a route.
     */
    private function guardRawMovementImmutability(): void
    {
        AttendanceRawMovement::updating(function (AttendanceRawMovement $movement) {
            $changed = array_diff(array_keys($movement->getDirty()), ['status', 'updated_at']);

            if ($changed !== []) {
                throw new LogicException('Raw attendance movements are immutable; only the status marker may change (attempted: '.implode(', ', $changed).').');
            }
        });

        AttendanceRawMovement::deleting(function () {
            throw new LogicException('Raw attendance movements are never deleted.');
        });
    }
}
