<?php

use App\Domain\Attendance\Connectors\Hikvision\HikvisionIsapiTransport;
use App\Domain\Attendance\Connectors\Zkteco\ZktecoBinaryTransport;

/*
| Pull transports for automatic attendance-device synchronisation.
| name (matches attendance_devices.integration_config.connector) => class implementing
| App\Domain\Attendance\Connectors\DeviceLogTransport.
|
| Only transports that exist in code are registered. See delivery/DEVICE_INTEGRATION.md for the
| verification status of each one (simulation only unless stated otherwise). Devices without a
| connector use the manual path.
*/
return [
    'transports' => [
        'hikvision_isapi' => HikvisionIsapiTransport::class,
        'zkteco_binary' => ZktecoBinaryTransport::class,
    ],

    /*
    | Device credential references (integration_config.password_ref => secret). Secrets live in the
    | environment, never in the database or source. ATTENDANCE_DEVICE_CREDENTIALS is a JSON object,
    | e.g. {"branch_a":"<password>"}; see .env.example for the placeholder.
    */
    'credentials' => (static function (): array {
        $decoded = json_decode((string) env('ATTENDANCE_DEVICE_CREDENTIALS', ''), true);

        return is_array($decoded) ? array_filter($decoded, 'is_string') : [];
    })(),
];
