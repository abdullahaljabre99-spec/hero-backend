<?php

namespace App\Domain\Attendance\Connectors;

use App\Application\Actions\Attendance\IngestDeviceMovementsAction;
use App\Domain\Attendance\Exceptions\UnsupportedConnectorException;
use App\Domain\Attendance\Models\AttendanceDevice;

/**
 * Chooses the connector for a device from integration_config.connector (default "manual").
 * Pull transports are registered in config/attendance_integration.php (`transports`: name => class
 * implementing DeviceLogTransport). An unknown name fails loudly; it is never replaced by manual.
 */
class AttendanceConnectorRegistry
{
    public const MANUAL = 'manual';

    public function connectorName(AttendanceDevice $device): string
    {
        return (string) (((array) $device->integration_config)['connector'] ?? self::MANUAL);
    }

    public function isPullDevice(AttendanceDevice $device): bool
    {
        return $this->connectorName($device) !== self::MANUAL;
    }

    /** @throws UnsupportedConnectorException */
    public function resolve(AttendanceDevice $device): AttendanceConnector
    {
        $name = $this->connectorName($device);

        if ($name === self::MANUAL) {
            return app(ManualEntryConnector::class);
        }

        $transportClass = config("attendance_integration.transports.{$name}");
        if (! is_string($transportClass) || ! is_a($transportClass, DeviceLogTransport::class, true)) {
            throw new UnsupportedConnectorException("No attendance device transport is registered for connector [{$name}].");
        }

        return new PullAttendanceConnector(app($transportClass), app(IngestDeviceMovementsAction::class));
    }
}
