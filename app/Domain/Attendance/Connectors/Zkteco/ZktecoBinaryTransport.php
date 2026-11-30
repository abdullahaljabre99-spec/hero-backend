<?php

namespace App\Domain\Attendance\Connectors\Zkteco;

use App\Domain\Attendance\Connectors\DeviceLogTransport;
use App\Domain\Attendance\Exceptions\DeviceTransportException;
use App\Domain\Attendance\Models\AttendanceDevice;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pull transport for ZKTeco standalone terminals that speak the ZKTeco binary protocol over TCP
 * (K14, K40 and K999 Pro are the Syrian-market targets; see delivery/DEVICE_INTEGRATION.md).
 *
 * HERO connects to the device (the device never calls HERO), reads the stored attendance log without
 * clearing it, and hands normalised records to PullAttendanceConnector -> IngestDeviceMovementsAction ->
 * RecordRawMovementAction, so employee mapping, company isolation, idempotency and processing stay in the
 * existing pipeline.
 *
 * VERIFICATION STATUS: wire format taken from the pyzk reference implementation; exercised with simulated
 * device streams only; NOT verified on physical hardware. Whether a given model/firmware enables this
 * protocol and how its attendance records are laid out (16 or 40 bytes) must be confirmed on the device.
 *
 * integration_config keys:
 *   connector       "zkteco_binary"
 *   host            device IP/hostname (loopback, link-local and unspecified addresses are refused)
 *   port            optional, default 4370
 *   password_ref    optional; name of an entry in config('attendance_integration.credentials') holding the
 *                   device's numeric Comm Key. Only needed when the device has a Comm Key set.
 *   timezone        REQUIRED in practice: the device stores local wall-clock time without an offset;
 *                   PullAttendanceConnector interprets it in this zone (default UTC if omitted).
 *   initial_lookback_days optional, default 7 (first sync only; later syncs resume from the newest stored punch)
 *
 * Event identity: the protocol supplies no event id, so the external id is a hash of
 * employee + device time + the two state bytes. Re-reading the whole log therefore never duplicates a punch.
 */
class ZktecoBinaryTransport implements DeviceLogTransport
{
    private const DEFAULT_PORT = 4370;

    private const CONNECT_TIMEOUT = 5.0;

    private const READ_TIMEOUT = 20.0;

    private readonly ZkStreamConnector $connector;

    public function __construct(?ZkStreamConnector $connector = null)
    {
        $this->connector = $connector ?? new SocketZkStreamConnector;
    }

    public function fetch(AttendanceDevice $device, array $config, ?CarbonInterface $since): iterable
    {
        $host = $this->host($config);
        $port = $this->port($config);
        $commKey = $this->commKey($config);
        $timezone = $this->timezone($config);

        $now = CarbonImmutable::now($timezone);
        $from = $since !== null
            ? CarbonImmutable::instance($since)->setTimezone($timezone)
            : $now->subDays(max(1, (int) ($config['initial_lookback_days'] ?? 7)));

        $stream = $this->connector->connect($host, $port, self::CONNECT_TIMEOUT, self::READ_TIMEOUT);

        try {
            $rows = (new ZkBinaryClient($stream))->readAttendance($commKey);
        } catch (DeviceTransportException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new DeviceTransportException('ZKTeco device exchange failed ('.$e::class.').');
        }

        $records = [];
        $invalid = 0;

        foreach ($rows as $row) {
            if ($row['time'] === null || $row['user_id'] === '') {
                $invalid++;

                continue;
            }

            $at = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $row['time'], $timezone);
            if ($at->lt($from)) {
                continue;
            }

            $records[] = [
                'employee_number' => $row['user_id'],
                'occurred_at' => $row['time'],
                'movement_type' => null,
                'external_event_id' => 'zk-'.sha1($row['user_id'].'|'.$row['time'].'|'.$row['status'].'|'.$row['punch']),
                'meta' => [
                    'zk_status' => $row['status'],
                    'zk_punch' => $row['punch'],
                ],
            ];
        }

        if ($invalid > 0) {
            Log::warning('ZKTeco device returned records without a valid user id or date; they were skipped.', [
                'device_id' => $device->id,
                'skipped' => $invalid,
            ]);
        }

        return $records;
    }

    /** @param array<string, mixed> $config */
    private function host(array $config): string
    {
        $host = strtolower(trim((string) ($config['host'] ?? '')));

        $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
        if ($host === '' || (! $isIp && ! preg_match('/^[a-z0-9]([a-z0-9.\-]*[a-z0-9])?$/', $host))) {
            throw new DeviceTransportException('ZKTeco device host is missing or invalid.');
        }
        if ($host === 'localhost' || $this->isForbiddenAddress($host)) {
            throw new DeviceTransportException('ZKTeco device host is not an allowed address.');
        }

        return $host;
    }

    /** @param array<string, mixed> $config */
    private function port(array $config): int
    {
        $port = (int) ($config['port'] ?? self::DEFAULT_PORT);
        if ($port < 1 || $port > 65535) {
            throw new DeviceTransportException('ZKTeco device port is invalid.');
        }

        return $port;
    }

    /** @param array<string, mixed> $config */
    private function timezone(array $config): string
    {
        $timezone = (string) ($config['timezone'] ?? 'UTC');
        if (! in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            throw new DeviceTransportException('ZKTeco device timezone is invalid.');
        }

        return $timezone;
    }

    /** @param array<string, mixed> $config */
    private function commKey(array $config): ?int
    {
        $ref = (string) ($config['password_ref'] ?? '');
        if ($ref === '') {
            return null;
        }

        $secret = config("attendance_integration.credentials.{$ref}");
        if (! is_string($secret) || $secret === '' || ! ctype_digit($secret) || (int) $secret > 0xFFFFFFFF) {
            throw new DeviceTransportException('ZKTeco device Comm Key reference is not configured or is not numeric.');
        }

        return (int) $secret;
    }

    private function isForbiddenAddress(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = ip2long($host);

            return $long === 0 || ($long >> 24) === 127 || ($long >> 16) === ((169 << 8) | 254);
        }

        return in_array($host, ['::1', '::'], true) || str_starts_with($host, 'fe80:');
    }
}
