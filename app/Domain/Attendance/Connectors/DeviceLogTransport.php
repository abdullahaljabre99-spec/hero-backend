<?php

namespace App\Domain\Attendance\Connectors;

use App\Domain\Attendance\Exceptions\DeviceTransportException;
use App\Domain\Attendance\Models\AttendanceDevice;
use Carbon\CarbonInterface;

/**
 * The vendor/protocol boundary of a pull connector: how raw logs are fetched from a device or its
 * vendor middleware (network protocol, SDK, vendor API). Supported device families register an
 * implementation explicitly in config/attendance_integration.php.
 *
 * Implementations MUST enforce their own connect/read timeouts and throw DeviceTransportException
 * on any communication failure. They must never log credentials from the device configuration.
 */
interface DeviceLogTransport
{
    /**
     * @param  array<string, mixed>  $config  the device's integration_config
     * @return iterable<array{employee_number: string, occurred_at: string, movement_type?: ?string, external_event_id?: ?string, meta?: array<string, mixed>}>
     *
     * @throws DeviceTransportException
     */
    public function fetch(AttendanceDevice $device, array $config, ?CarbonInterface $since): iterable;
}
