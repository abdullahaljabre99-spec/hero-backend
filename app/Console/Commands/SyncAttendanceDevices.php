<?php

namespace App\Console\Commands;

use App\Domain\Attendance\Connectors\AttendanceConnectorRegistry;
use App\Domain\Attendance\Models\AttendanceDevice;
use App\Jobs\SyncAttendanceDeviceJob;
use Illuminate\Console\Command;

class SyncAttendanceDevices extends Command
{
    protected $signature = 'attendance:sync-devices';

    protected $description = 'Queue a synchronisation job for every active device that uses an automatic (pull) connector.';

    public function handle(AttendanceConnectorRegistry $registry): int
    {
        $queued = 0;

        AttendanceDevice::query()->withoutGlobalScopes()->where('status', 'active')->each(function (AttendanceDevice $device) use ($registry, &$queued) {
            if ($registry->isPullDevice($device)) {
                SyncAttendanceDeviceJob::dispatch($device->id);
                $queued++;
            }
        });

        $this->info("Queued {$queued} device sync job(s).");

        return self::SUCCESS;
    }
}
