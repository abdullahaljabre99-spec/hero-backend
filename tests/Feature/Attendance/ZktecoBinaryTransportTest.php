<?php

use App\Domain\Attendance\Connectors\AttendanceConnectorRegistry;
use App\Domain\Attendance\Connectors\ManualEntryConnector;
use App\Domain\Attendance\Connectors\Zkteco\ZkProtocol;
use App\Domain\Attendance\Connectors\Zkteco\ZkStream;
use App\Domain\Attendance\Connectors\Zkteco\ZkStreamConnector;
use App\Domain\Attendance\Connectors\Zkteco\ZktecoBinaryTransport;
use App\Domain\Attendance\Exceptions\DeviceTransportException;
use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
| SIMULATION tests. A scripted fake device speaks the ZKTeco binary protocol as described by the pyzk reference
| implementation (framing, buffered attendance read, 16/40-byte records). The device side is encoded
| independently of the production client. This proves HERO's handling (framing, auth, chunking, mapping,
| idempotency, timezone, failure modes, read-only behaviour). It does NOT prove that a K14, K40 or K999 Pro
| answers exactly like this.
*/

/** Device-side time encoding (reference formula, independent of ZkProtocol). */
function zkEncodeTime(string $local): int
{
    $t = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $local, 'UTC');

    return ((($t->year % 100) * 12 * 31) + (($t->month - 1) * 31) + $t->day - 1) * 86400
        + ($t->hour * 60 + $t->minute) * 60 + $t->second;
}

/** @param list<array{0: string|int, 1: string, 2?: int, 3?: int}> $punches [user, 'Y-m-d H:i:s', status, punch] */
function zkRecords(array $punches, int $size = 16): string
{
    $blob = '';
    foreach ($punches as $p) {
        $status = $p[2] ?? 1;
        $punch = $p[3] ?? 0;
        $time = pack('V', zkEncodeTime($p[1]));
        $blob .= $size === 16
            ? pack('V', (int) $p[0]).$time.chr($status).chr($punch).str_repeat("\0", 2).pack('V', 0)
            : pack('v', 1).str_pad((string) $p[0], 24, "\0").chr($status).$time.chr($punch).str_repeat("\0", 8);
    }

    return $blob;
}

class ZkFakeDevice implements ZkStream, ZkStreamConnector
{
    /** @var list<int> */
    public array $commandsReceived = [];

    public bool $closed = false;

    public int $connects = 0;

    private string $outbox = '';

    public function __construct(
        public string $records = '',
        public int $recordCount = 0,
        public bool $requireAuth = false,
        public int $commKey = 0,
        public ?int $failReadAtFrame = null,
        public bool $corruptMagic = false,
        public ?int $overrideDeclared = null,
        public ?string $sizesOverride = null,
        public ?string $connectError = null,
    ) {}

    public function connect(string $host, int $port, float $connectTimeout, float $readTimeout): ZkStream
    {
        $this->connects++;
        if ($this->connectError !== null) {
            throw new DeviceTransportException($this->connectError);
        }
        $this->outbox = '';
        $this->closed = false;

        return $this;
    }

    private function frame(int $cmd, string $data = '', int $session = 4242): string
    {
        $magic = $this->corruptMagic ? 0xDEAD : ZkProtocol::MAGIC_1;
        $packet = pack('v4', $cmd, 0, $session, 7).$data;

        return pack('vvV', $magic, ZkProtocol::MAGIC_2, strlen($packet)).$packet;
    }

    public function write(string $bytes): void
    {
        $top = unpack('vm1/vm2/Vlen', substr($bytes, 0, 8));
        $head = unpack('vcmd/vsum/vsession/vreply', substr($bytes, 8, 8));
        $data = substr($bytes, 16);
        $cmd = $head['cmd'];
        $this->commandsReceived[] = $cmd;

        switch ($cmd) {
            case ZkProtocol::CMD_CONNECT:
                $this->outbox .= $this->requireAuth
                    ? $this->frame(ZkProtocol::CMD_ACK_UNAUTH)
                    : $this->frame(ZkProtocol::CMD_ACK_OK);
                break;
            case ZkProtocol::CMD_AUTH:
                $ok = $data === ZkProtocol::commKey($this->commKey, 4242);
                $this->outbox .= $this->frame($ok ? ZkProtocol::CMD_ACK_OK : ZkProtocol::CMD_ACK_UNAUTH);
                break;
            case ZkProtocol::CMD_GET_FREE_SIZES:
                $sizes = $this->sizesOverride ?? pack('V20', ...array_replace(array_fill(0, 20, 0), [8 => $this->recordCount]));
                $this->outbox .= $this->frame(ZkProtocol::CMD_ACK_OK, $sizes);
                break;
            case ZkProtocol::CMD_PREPARE_BUFFER:
                $total = 4 + strlen($this->records);
                $this->outbox .= $this->frame(ZkProtocol::CMD_ACK_OK, "\0".pack('V', $total));
                break;
            case ZkProtocol::CMD_READ_BUFFER:
                $range = unpack('Vstart/Vsize', $data);
                $full = pack('V', $this->overrideDeclared ?? strlen($this->records)).$this->records;
                $slice = substr($full, $range['start'], $range['size']);
                $this->outbox .= $this->frame(ZkProtocol::CMD_PREPARE_DATA, pack('V', strlen($slice)))
                    .$this->frame(ZkProtocol::CMD_DATA, $slice)
                    .$this->frame(ZkProtocol::CMD_ACK_OK);
                break;
            default: // FREE_DATA, EXIT
                $this->outbox .= $this->frame(ZkProtocol::CMD_ACK_OK);
        }
    }

    public function read(int $length): string
    {
        if ($this->failReadAtFrame !== null && count($this->commandsReceived) >= $this->failReadAtFrame) {
            throw new DeviceTransportException('ZKTeco device did not answer in time.');
        }
        if (strlen($this->outbox) < $length) {
            throw new DeviceTransportException('ZKTeco device closed the connection unexpectedly.');
        }
        $out = substr($this->outbox, 0, $length);
        $this->outbox = substr($this->outbox, $length);

        return $out;
    }

    public function close(): void
    {
        $this->closed = true;
    }
}

function zkDevice(?Company $company = null, array $config = []): AttendanceDevice
{
    return AttendanceDevice::factory()->create([
        'company_id' => ($company ?? Company::factory()->create())->id,
        'status' => 'active',
        'integration_config' => array_merge([
            'connector' => 'zkteco_binary', 'host' => '192.168.10.30', 'timezone' => 'Asia/Damascus',
        ], $config),
    ]);
}

function zkUse(ZkFakeDevice $fake): void
{
    app()->bind(ZktecoBinaryTransport::class, fn () => new ZktecoBinaryTransport($fake));
}

function zkSync(AttendanceDevice $device): int
{
    return app(AttendanceConnectorRegistry::class)->resolve($device)->sync($device);
}

test('protocol helpers match vectors generated by running the pyzk reference implementation', function () {
    // Every expected value below was produced by executing pyzk's own checksum / header / make_commkey /
    // decode_time code (see delivery/DEVICE_INTEGRATION.md). They check the PHP port, not a physical device.
    foreach ([
        ['', 65534], ['a5', 65369], ['4dca', 13745], ['182530', 55990], ['bb1d6d132cded623', 52435],
        ['71174494d6493c9d5c3460be31201e69', 61737], ['fedaa0eee8b9997f5c7c2999fdafe59325', 41806],
    ] as [$hex, $want]) {
        expect(ZkProtocol::checksum(hex2bin($hex)))->toBe($want);
    }

    foreach ([
        [1000, '', 0, 65534, 'e80317fc00000000'],
        [50, '', 1234, 7, '3200f3fad2040800'],
        [1504, '00000000c0ff0000', 4321, 65533, 'e0057ee9e110feff00000000c0ff0000'],
        [1102, '01020304', 99, 5, '4e0444f56300060001020304'],
    ] as [$command, $dataHex, $session, $reply, $wantHex]) {
        $frame = ZkProtocol::buildFrame($command, hex2bin($dataHex), $session, $reply)['frame'];
        expect(substr($frame, 0, 8))->toBe(pack('vvV', 0x5050, 0x7282, strlen($frame) - 8))
            ->and(bin2hex(substr($frame, 8)))->toBe($wantHex);
    }

    foreach ([
        [0, 0, '617d3279'], [0, 12345, '617d3249'], [1, 1, '61fd3279'], [123456, 777, '267f32fa'],
        [999999, 65535, '22813296'], [54321, 2, '4af13279'], [11, 4000, '61ad3276'],
    ] as [$key, $session, $wantHex]) {
        expect(bin2hex(ZkProtocol::commKey($key, $session)))->toBe($wantHex);
    }

    foreach ([
        [0, '2000-01-01 00:00:00'], [59, '2000-01-01 00:00:59'], [3600, '2000-01-01 01:00:00'], [86400, '2000-01-02 00:00:00'],
        [800000000, '2024-11-22 06:13:20'], [828000000, '2025-10-05 08:00:00'], [268435455, '2008-05-07 21:24:15'],
    ] as [$packed, $want]) {
        expect(ZkProtocol::decodeTime($packed))->toBe($want);
    }
});

test('the connector is registered, explicit, and does not affect devices without it', function () {
    expect(config('attendance_integration.transports.zkteco_binary'))->toBe(ZktecoBinaryTransport::class)
        ->and(config('attendance_integration.transports.hikvision_isapi'))->not->toBeNull();

    $manual = AttendanceDevice::factory()->create(['company_id' => Company::factory()->create()->id, 'status' => 'active']);
    expect(app(AttendanceConnectorRegistry::class)->resolve($manual))->toBeInstanceOf(ManualEntryConnector::class);
});

test('16-byte records are read, mapped to employees, converted from device time and stored with evidence', function () {
        $this->travelTo(new \DateTimeImmutable(
        '2026-10-20 18:00:00',
        new \DateTimeZone('Asia/Damascus')
    ));
    $device = zkDevice();
    Employee::factory()->create(['company_id' => $device->company_id, 'employee_number' => '101']);
    $fake = new ZkFakeDevice(zkRecords([[101, '2026-10-20 08:12:00', 1, 0], [101, '2026-10-20 16:30:00', 1, 1]]), 2);
    zkUse($fake);

    $created = zkSync($device);

    expect($created)->toBe(2);
    $row = AttendanceRawMovement::where('device_id', $device->id)->orderBy('occurred_at')->first();
    expect($row->occurred_at->utc()->format('Y-m-d H:i'))->toBe('2026-10-20 05:12') // Damascus UTC+3
        ->and($row->employee_id)->not->toBeNull()
        ->and($row->company_id)->toBe($device->company_id)
        ->and($row->branch_id)->toBe($device->branch_id)
        ->and($row->raw_payload['verification_method'])->toBe('fingerprint')
        ->and($row->raw_payload['meta'])->toBe(['zk_status' => 1, 'zk_punch' => 0])
        ->and($row->external_event_id)->toStartWith('zk-');
    expect($fake->closed)->toBeTrue();
});

test('40-byte records with text user ids are supported', function () {
    $this->travelTo(new \DateTimeImmutable(
        '2026-10-20 18:00:00',
        new \DateTimeZone('Asia/Damascus')
    ));

    $device = zkDevice();
    Employee::factory()->create(['company_id' => $device->company_id, 'employee_number' => 'EMP-7']);
    zkUse(new ZkFakeDevice(zkRecords([['EMP-7', '2026-10-20 09:00:00']], 40), 1));

    expect(zkSync($device))->toBe(1);
    expect(AttendanceRawMovement::where('device_id', $device->id)->first()->employee_number)->toBe('EMP-7');
});

test('a log larger than one buffer slice is read across several chunks', function () {
    $device = zkDevice(null, ['initial_lookback_days' => 90]);
    $punches = [];
    for ($i = 0; $i < 5000; $i++) {
        $punches[] = [1000 + ($i % 50), CarbonImmutable::parse('2026-10-01 00:00:00')->addMinutes($i)->format('Y-m-d H:i:s')];
    }
    $fake = new ZkFakeDevice(zkRecords($punches), 5000);
    zkUse($fake);

    expect(zkSync($device))->toBe(5000)
        ->and(count(array_keys($fake->commandsReceived, ZkProtocol::CMD_READ_BUFFER, true)))->toBe(2);
});

test('re-reading the whole device log never duplicates punches and keeps distinct punches', function () {
        $this->travelTo(new \DateTimeImmutable(
        '2026-10-20 18:00:00',
        new \DateTimeZone('Asia/Damascus')
    ));
    $device = zkDevice();
    $fake = new ZkFakeDevice(zkRecords([[5, '2026-10-20 08:00:00'], [5, '2026-10-20 08:00:30'], [5, '2026-10-20 17:00:00']]), 3);
    zkUse($fake);

    $first = zkSync($device);
    $second = zkSync($device);

    expect($first)->toBe(3)->and($second)->toBe(0)
        ->and(AttendanceRawMovement::where('device_id', $device->id)->count())->toBe(3);
});

test('new punches after an earlier sync are picked up without re-creating the old ones', function () {
        $this->travelTo(new \DateTimeImmutable(
        '2026-10-20 18:00:00',
        new \DateTimeZone('Asia/Damascus')
    ));
    $device = zkDevice();
    zkUse(new ZkFakeDevice(zkRecords([[5, '2026-10-20 08:00:00']]), 1));
    expect(zkSync($device))->toBe(1);

    zkUse(new ZkFakeDevice(zkRecords([[5, '2026-10-20 08:00:00'], [5, '2026-10-20 17:00:00']]), 2));
    expect(zkSync($device))->toBe(1)->and(AttendanceRawMovement::where('device_id', $device->id)->count())->toBe(2);
});

test('an unknown device user id is kept as an unresolved raw movement and never assigned to someone else', function () {
        $this->travelTo(new \DateTimeImmutable(
        '2026-10-20 18:00:00',
        new \DateTimeZone('Asia/Damascus')
    ));
    $device = zkDevice();
    Employee::factory()->create(['company_id' => $device->company_id, 'employee_number' => '101']);
    zkUse(new ZkFakeDevice(zkRecords([[999, '2026-10-20 08:00:00']]), 1));

    zkSync($device);

    $row = AttendanceRawMovement::where('device_id', $device->id)->first();
    expect($row->employee_id)->toBeNull()->and($row->employee_number)->toBe('999');
});

test('employees of another company are never matched', function () {
        $this->travelTo(new \DateTimeImmutable(
        '2026-10-20 18:00:00',
        new \DateTimeZone('Asia/Damascus')
    ));
    $device = zkDevice();
    $other = Company::factory()->create();
    Employee::factory()->create(['company_id' => $other->id, 'employee_number' => '101']);
    zkUse(new ZkFakeDevice(zkRecords([[101, '2026-10-20 08:00:00']]), 1));

    zkSync($device);

    $row = AttendanceRawMovement::where('device_id', $device->id)->first();
    expect($row->employee_id)->toBeNull()->and($row->company_id)->toBe($device->company_id);
    expect(AttendanceRawMovement::where('company_id', $other->id)->count())->toBe(0);
});

test('the first sync only reads the configured lookback window', function () {
    $device = zkDevice(null, ['initial_lookback_days' => 2]);
    $recent = CarbonImmutable::now('Asia/Damascus')->subHours(3)->format('Y-m-d H:i:s');
    $old = CarbonImmutable::now('Asia/Damascus')->subDays(30)->format('Y-m-d H:i:s');
    zkUse(new ZkFakeDevice(zkRecords([[1, $old], [1, $recent]]), 2));

    expect(zkSync($device))->toBe(1);
});

test('records with an impossible calendar date are skipped without aborting the batch', function () {
        $this->travelTo(new \DateTimeImmutable(
        '2026-10-20 18:00:00',
        new \DateTimeZone('Asia/Damascus')
    ));
    $device = zkDevice();
    // 2026-02-31 is representable in the packed format but is not a real date.
    $badPacked = ((26 * 12 * 31) + (1 * 31) + 30) * 86400;
    $bad = pack('V', 7).pack('V', $badPacked)."\x01\x00\0\0".pack('V', 0);
    zkUse(new ZkFakeDevice($bad.zkRecords([[8, '2026-10-20 09:00:00']]), 2));

    expect(zkSync($device))->toBe(1);
});

test('a device with a Comm Key is authenticated and a wrong or missing key fails clearly', function () {
        $this->travelTo(new \DateTimeImmutable(
        '2026-10-20 18:00:00',
        new \DateTimeZone('Asia/Damascus')
    ));
    config(['attendance_integration.credentials.zk_ok' => '4321', 'attendance_integration.credentials.zk_bad' => '1111']);

    $ok = zkDevice(null, ['password_ref' => 'zk_ok']);
    zkUse(new ZkFakeDevice(zkRecords([[1, '2026-10-20 08:00:00']]), 1, requireAuth: true, commKey: 4321));
    expect(zkSync($ok))->toBe(1);

    $bad = zkDevice(null, ['password_ref' => 'zk_bad']);
    zkUse(new ZkFakeDevice('', 0, requireAuth: true, commKey: 4321));
    expect(fn () => zkSync($bad))->toThrow(DeviceTransportException::class, 'rejected the configured Comm Key');

    $none = zkDevice();
    zkUse(new ZkFakeDevice('', 0, requireAuth: true, commKey: 4321));
    expect(fn () => zkSync($none))->toThrow(DeviceTransportException::class, 'requires a Comm Key');
});

test('a Comm Key never appears in exception messages', function () {
    config(['attendance_integration.credentials.zk_bad' => '987654']);
    $device = zkDevice(null, ['password_ref' => 'zk_bad']);
    zkUse(new ZkFakeDevice('', 0, requireAuth: true, commKey: 1));

    try {
        zkSync($device);
        $this->fail('expected an exception');
    } catch (DeviceTransportException $e) {
        expect($e->getMessage())->not->toContain('987654');
    }
});

test('connection failures, timeouts and corrupt frames raise a transport exception and store nothing', function () {
    $device = zkDevice();

    zkUse(new ZkFakeDevice(connectError: 'ZKTeco device unreachable (socket error 111).'));
    expect(fn () => zkSync($device))->toThrow(DeviceTransportException::class, 'unreachable');

    zkUse(new ZkFakeDevice(zkRecords([[1, '2026-10-20 08:00:00']]), 1, failReadAtFrame: 4));
    expect(fn () => zkSync($device))->toThrow(DeviceTransportException::class, 'did not answer in time');

    zkUse(new ZkFakeDevice(zkRecords([[1, '2026-10-20 08:00:00']]), 1, corruptMagic: true));
    expect(fn () => zkSync($device))->toThrow(DeviceTransportException::class, 'unrecognised frame');

    expect(AttendanceRawMovement::where('device_id', $device->id)->count())->toBe(0);
});

test('a truncated or inconsistent transfer is rejected as a whole', function () {
    $device = zkDevice();
    zkUse(new ZkFakeDevice(zkRecords([[1, '2026-10-20 08:00:00'], [2, '2026-10-20 08:01:00']]), 2, overrideDeclared: 9999));
    expect(fn () => zkSync($device))->toThrow(DeviceTransportException::class, 'incomplete');

    zkUse(new ZkFakeDevice(zkRecords([[1, '2026-10-20 08:00:00']]), 3)); // count says 3, data holds 1
    expect(fn () => zkSync($device))->toThrow(DeviceTransportException::class);

    expect(AttendanceRawMovement::where('device_id', $device->id)->count())->toBe(0);
});

test('the legacy 8-byte record layout and absurd counters are refused instead of guessed', function () {
    $device = zkDevice();
    zkUse(new ZkFakeDevice(str_repeat("\0", 16), 2));
    expect(fn () => zkSync($device))->toThrow(DeviceTransportException::class, 'not supported');

    zkUse(new ZkFakeDevice('', 5_000_000));
    expect(fn () => zkSync($device))->toThrow(DeviceTransportException::class, 'implausible');

    zkUse(new ZkFakeDevice('', 0, sizesOverride: 'short'));
    expect(fn () => zkSync($device))->toThrow(DeviceTransportException::class, 'storage counters');
});

test('an empty device log is a successful no-op', function () {
    $device = zkDevice();
    zkUse(new ZkFakeDevice('', 0));

    expect(zkSync($device))->toBe(0);
});

test('the session only reads: no clear, disable, restart, write or user-management command is ever sent', function () {
    $device = zkDevice();
    $fake = new ZkFakeDevice(zkRecords([[1, '2026-10-20 08:00:00']]), 1);
    zkUse($fake);

    zkSync($device);

    $allowed = [
        ZkProtocol::CMD_CONNECT, ZkProtocol::CMD_EXIT, ZkProtocol::CMD_GET_FREE_SIZES, ZkProtocol::CMD_PREPARE_BUFFER,
        ZkProtocol::CMD_READ_BUFFER, ZkProtocol::CMD_FREE_DATA, ZkProtocol::CMD_AUTH,
    ];
    expect(array_diff($fake->commandsReceived, $allowed))->toBe([])
        ->and($fake->commandsReceived[0])->toBe(ZkProtocol::CMD_CONNECT)
        ->and(end($fake->commandsReceived))->toBe(ZkProtocol::CMD_EXIT);
});

test('invalid or forbidden configuration is rejected before any connection is made', function (array $config, string $message) {
    $device = zkDevice(null, $config);
    $fake = new ZkFakeDevice;
    zkUse($fake);

    expect(fn () => zkSync($device))->toThrow(DeviceTransportException::class, $message);
    expect($fake->connects)->toBe(0);
})->with([
    'missing host' => [['host' => ''], 'host is missing or invalid'],
    'loopback' => [['host' => '127.0.0.1'], 'not an allowed address'],
    'localhost' => [['host' => 'localhost'], 'not an allowed address'],
    'cloud metadata' => [['host' => '169.254.169.254'], 'not an allowed address'],
    'bad characters' => [['host' => 'a b;c'], 'host is missing or invalid'],
    'bad port' => [['port' => 70000], 'port is invalid'],
    'bad timezone' => [['timezone' => 'Mars/Base'], 'timezone is invalid'],
    'unconfigured comm key reference' => [['password_ref' => 'nope'], 'Comm Key reference'],
]);

test('a company cannot pull for another company\'s device and ingestion stays on the device company', function () {
        $this->travelTo(new \DateTimeImmutable(
        '2026-10-20 18:00:00',
        new \DateTimeZone('Asia/Damascus')
    ));
    $a = zkDevice();
    $b = zkDevice();
    Employee::factory()->create(['company_id' => $b->company_id, 'employee_number' => '55']);
    zkUse(new ZkFakeDevice(zkRecords([[55, '2026-10-20 08:00:00']]), 1));

    zkSync($a);

    expect(AttendanceRawMovement::where('device_id', $a->id)->first()->employee_id)->toBeNull()
        ->and(AttendanceRawMovement::where('company_id', $b->company_id)->count())->toBe(0);
});
