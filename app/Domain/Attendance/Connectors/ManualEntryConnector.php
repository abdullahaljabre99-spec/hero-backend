<?php

namespace App\Domain\Attendance\Connectors;

use App\Domain\Attendance\Models\AttendanceDevice;

/**
 * The "manual sync/upload fallback" required by docs/CLAUDE.md §11 and
 * docs/DATABASE.md §14 alongside any real device integration. Manual
 * entry itself is pushed synchronously through
 * AttendanceRawMovementController::store (an authorized user or
 * connected system posts a movement directly), not pulled by a
 * scheduled sync — so this connector's sync() is a correct no-op rather
 * than a placeholder pretending to do work. It exists to satisfy the
 * AttendanceConnector contract for a device whose integration_config
 * marks it as manual, so device-agnostic code (e.g. a "sync all devices"
 * command) can treat every device uniformly without special-casing.
 */
class ManualEntryConnector implements AttendanceConnector
{
    public function sync(AttendanceDevice $device): int
    {
        return 0;
    }
}
