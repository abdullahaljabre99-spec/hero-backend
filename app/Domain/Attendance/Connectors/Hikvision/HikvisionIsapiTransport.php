<?php

namespace App\Domain\Attendance\Connectors\Hikvision;

use App\Domain\Attendance\Connectors\DeviceLogTransport;
use App\Domain\Attendance\Exceptions\DeviceTransportException;
use App\Domain\Attendance\Models\AttendanceDevice;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Pull transport for Hikvision access-control / attendance terminals that expose the ISAPI interface.
 *
 * VERIFICATION STATUS (see delivery/DEVICE_INTEGRATION.md): the request shape below
 * (POST /ISAPI/AccessControl/AcsEvent?format=json, HTTP Digest auth, AcsEventCond with searchID,
 * searchResultPosition, maxResults, major, optional minor, startTime/endTime) is taken from developer
 * reports; the official ISAPI documents are only released under NDA (tpp.hikvision.com). The response
 * mapping (AcsEvent.InfoList[].time / employeeNoString / minor, AcsEvent.numOfMatches and
 * responseStatusStrg) follows the same community-reported structure. It has been exercised with
 * simulated HTTP responses only and has NOT been verified against a physical device.
 *
 * integration_config keys:
 *   connector       "hikvision_isapi"
 *   host            device IP/hostname (loopback and link-local addresses are refused)
 *   port            optional, default 80 (443 when scheme is https)
 *   scheme          optional "http" (default) | "https"
 *   username        device account
 *   password_ref    name of an entry in config('attendance_integration.credentials'); the password itself
 *                   is never stored in the database or logged
 *   minor           optional event minor code (device models differ; omitted = all minors of major 5)
 *   timezone        optional, used by PullAttendanceConnector for offset-less device times
 *   verify_tls      optional bool, default true
 *   initial_lookback_days optional, default 7 (first sync only)
 */
class HikvisionIsapiTransport implements DeviceLogTransport
{
    private const PATH = '/ISAPI/AccessControl/AcsEvent?format=json';

    /** Devices commonly cap a page at 30 results. */
    private const PAGE_SIZE = 30;

    private const MAX_PAGES = 500;

    private const MAJOR_EVENT = 5;

    public function fetch(AttendanceDevice $device, array $config, ?CarbonInterface $since): iterable
    {
        $base = $this->baseUrl($config);
        $username = trim((string) ($config['username'] ?? ''));
        $password = $this->password($config);
        $timezone = (string) ($config['timezone'] ?? 'UTC');

        $end = CarbonImmutable::now($timezone);
        $start = $since !== null
            ? CarbonImmutable::instance($since)->setTimezone($timezone)
            : $end->subDays(max(1, (int) ($config['initial_lookback_days'] ?? 7)));

        $searchId = (string) Str::uuid();
        $position = 0;
        $records = [];

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $cond = [
                'searchID' => $searchId,
                'searchResultPosition' => $position,
                'maxResults' => self::PAGE_SIZE,
                'major' => self::MAJOR_EVENT,
                'startTime' => $start->format('Y-m-d\TH:i:sP'),
                'endTime' => $end->format('Y-m-d\TH:i:sP'),
            ];
            if (isset($config['minor']) && is_numeric($config['minor'])) {
                $cond['minor'] = (int) $config['minor'];
            }

            try {
                $response = Http::withDigestAuth($username, $password)
                    ->connectTimeout(5)
                    ->timeout(20)
                    ->withOptions(['verify' => (bool) ($config['verify_tls'] ?? true)])
                    ->acceptJson()
                    ->asJson()
                    ->post($base.self::PATH, ['AcsEventCond' => $cond]);
            } catch (Throwable $e) {
                // Class only: the underlying message may contain the URL or credentials.
                throw new DeviceTransportException('Hikvision device unreachable ('.$e::class.').', 0, null);
            }

            if ($response->status() === 401 || $response->status() === 403) {
                throw new DeviceTransportException('Hikvision device rejected the configured credentials.');
            }
            if (! $response->successful()) {
                throw new DeviceTransportException('Hikvision device returned HTTP '.$response->status().'.');
            }

            $body = $response->json();
            $acs = is_array($body) ? ($body['AcsEvent'] ?? null) : null;
            if (! is_array($acs)) {
                throw new DeviceTransportException('Hikvision device returned an unrecognised response.');
            }

            $list = $acs['InfoList'] ?? [];
            $list = is_array($list) ? $list : [];
            $matches = (int) ($acs['numOfMatches'] ?? count($list));

            foreach ($list as $item) {
                $record = $this->map($item);
                if ($record !== null) {
                    $records[] = $record;
                }
            }

            $status = strtoupper(trim((string) ($acs['responseStatusStrg'] ?? '')));
            if ($matches <= 0 || $status === 'OK' || $status === 'NO MATCH' || $status === 'NO MORE') {
                break;
            }

            $position += $matches;
        }

        return $records;
    }

    /**
     * serialNo is not used as identity: reporters note it can repeat or skip, so the external id is a
     * stable hash of employee + device-reported time + event minor. Duplicate reads collapse in ingestion.
     *
     * @return array{employee_number: string, occurred_at: string, movement_type: null, external_event_id: string}|null
     */
    private function map(mixed $item): ?array
    {
        if (! is_array($item)) {
            return null;
        }

        $employee = trim((string) ($item['employeeNoString'] ?? ''));
        $time = trim((string) ($item['time'] ?? ''));

        if ($employee === '' || $time === '') {
            return null;
        }

        return [
            'employee_number' => $employee,
            'occurred_at' => $time,
            'movement_type' => null,
            'external_event_id' => 'hik-'.sha1($employee.'|'.$time.'|'.($item['minor'] ?? '')),
        ];
    }

    /** @param array<string, mixed> $config */
    private function baseUrl(array $config): string
    {
        $host = strtolower(trim((string) ($config['host'] ?? '')));
        $scheme = (($config['scheme'] ?? 'http') === 'https') ? 'https' : 'http';

        if ($host === '' || ! preg_match('/^[a-z0-9]([a-z0-9.\-]*[a-z0-9])?$/', $host) && filter_var($host, FILTER_VALIDATE_IP) === false) {
            throw new DeviceTransportException('Hikvision device host is missing or invalid.');
        }

        if ($host === 'localhost' || $this->isForbiddenAddress($host)) {
            throw new DeviceTransportException('Hikvision device host is not an allowed address.');
        }

        $port = (int) ($config['port'] ?? ($scheme === 'https' ? 443 : 80));
        if ($port < 1 || $port > 65535) {
            throw new DeviceTransportException('Hikvision device port is invalid.');
        }

        return "{$scheme}://{$host}:{$port}";
    }

    /** Loopback, unspecified and link-local (incl. cloud metadata) addresses are never device addresses. */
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

    /** @param array<string, mixed> $config */
    private function password(array $config): string
    {
        $ref = (string) ($config['password_ref'] ?? '');
        $password = $ref === '' ? null : config("attendance_integration.credentials.{$ref}");

        if (! is_string($password) || $password === '') {
            throw new DeviceTransportException('Hikvision device credential reference is not configured.');
        }

        return $password;
    }
}
