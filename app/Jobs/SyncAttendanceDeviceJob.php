<?php

namespace App\Jobs;

use App\Domain\Attendance\Connectors\AttendanceConnectorRegistry;
use App\Domain\Attendance\Models\AttendanceDevice;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pulls raw movements for one device through its registered connector. Safe to run more than once:
 * ingestion is idempotent on (device_id, external_event_id). On failure the device is flagged
 * `needs_review` (spec §12.2 device state) and the job is retried with backoff; only the exception
 * class and device id are logged — never configuration or credentials.
 */
class SyncAttendanceDeviceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(public readonly int $attendanceDeviceId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(AttendanceConnectorRegistry $registry): void
    {
        $device = AttendanceDevice::find($this->attendanceDeviceId);

        if ($device === null) {
            return;
        }

        try {
            $registry->resolve($device)->sync($device);
        } catch (Throwable $e) {
            Log::warning('Attendance device sync failed', ['device_id' => $device->id, 'company_id' => $device->company_id, 'error' => $e::class]);
            $device->forceFill(['status' => 'needs_review'])->saveQuietly();

            throw $e;
        }
    }
}
