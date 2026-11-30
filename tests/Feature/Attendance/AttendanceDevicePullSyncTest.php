<?php

use App\Domain\Attendance\Connectors\AttendanceConnectorRegistry;
use App\Domain\Attendance\Connectors\DeviceLogTransport;
use App\Domain\Attendance\Exceptions\DeviceTransportException;
use App\Domain\Attendance\Exceptions\UnsupportedConnectorException;
use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Jobs\SyncAttendanceDeviceJob;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

/** Deterministic protocol-level fixture: NOT a vendor implementation. */
class FakeLogTransport implements DeviceLogTransport
{
    public static array $records = [];

    public static ?string $failWith = null;

    public static ?CarbonInterface $lastSince = null;

    public function fetch(AttendanceDevice $device, array $config, ?CarbonInterface $since): iterable
    {
        self::$lastSince = $since;
        if (self::$failWith !== null) {
            throw new DeviceTransportException(self::$failWith);
        }

        return self::$records;
    }
}

function pullDevice(?Company $company = null, array $config = []): AttendanceDevice
{
    $company ??= Company::factory()->create();
    config(['attendance_integration.transports.fake' => FakeLogTransport::class]);
    FakeLogTransport::$records = [];
    FakeLogTransport::$failWith = null;

    return AttendanceDevice::factory()->create([
        'company_id' => $company->id,
        'status' => 'active',
        'integration_config' => array_merge(['connector' => 'fake', 'timezone' => 'Asia/Damascus', 'secret' => 'S3CRET'], $config),
    ]);
}

test('a pull sync ingests records as immutable raw movements', function () {
    $device = pullDevice();
    Employee::factory()->create(['company_id' => $device->company_id, 'employee_number' => 'E-100']);
    FakeLogTransport::$records = [
        ['employee_number' => 'E-100', 'occurred_at' => '2026-03-01 08:12:00', 'movement_type' => 'in', 'external_event_id' => 'a1'],
        ['employee_number' => 'E-100', 'occurred_at' => '2026-03-01 16:30:00', 'movement_type' => 'out', 'external_event_id' => 'a2'],
    ];

    $created = app(AttendanceConnectorRegistry::class)->resolve($device)->sync($device);

    expect($created)->toBe(2);
    $row = AttendanceRawMovement::where('external_event_id', 'a1')->first();
    expect($row->employee_id)->not->toBeNull()->and($row->device_id)->toBe($device->id)->and($row->company_id)->toBe($device->company_id);
    // 08:12 in Asia/Damascus (+03:00) is 05:12 UTC — device timezone honoured
    expect($row->occurred_at->utc()->format('Y-m-d H:i'))->toBe('2026-03-01 05:12');
});

test('a pull sync preserves only whitelisted protocol metadata in the raw evidence', function () {
    $device = pullDevice();
    FakeLogTransport::$records = [[
        'employee_number' => 'E-100',
        'occurred_at' => '2026-03-01 08:12:00',
        'external_event_id' => 'meta-1',
        'meta' => [
            'zk_status' => 1,
            'zk_punch' => 0,
            'comm_key' => 'must-not-be-stored',
            'nested' => ['secret' => 'must-not-be-stored'],
        ],
    ]];

    app(AttendanceConnectorRegistry::class)->resolve($device)->sync($device);

    $row = AttendanceRawMovement::where('device_id', $device->id)->firstOrFail();
    expect($row->raw_payload['meta'])->toBe(['zk_status' => 1, 'zk_punch' => 0]);
});

test('a pull sync stores supported verification methods without biometric secrets', function () {
    $device = pullDevice();
    FakeLogTransport::$records = [
        ['employee_number' => 'DEMO-1', 'occurred_at' => '2026-03-01 08:00:00', 'external_event_id' => 'demo-fingerprint', 'verification_method' => 'fingerprint'],
        ['employee_number' => 'DEMO-2', 'occurred_at' => '2026-03-01 08:01:00', 'external_event_id' => 'demo-face', 'verification_method' => 'face'],
        ['employee_number' => 'DEMO-3', 'occurred_at' => '2026-03-01 08:02:00', 'external_event_id' => 'demo-card', 'verification_method' => 'card'],
        ['employee_number' => 'DEMO-4', 'occurred_at' => '2026-03-01 08:03:00', 'external_event_id' => 'demo-pin', 'verification_method' => 'pin'],
    ];

    expect(app(AttendanceConnectorRegistry::class)->resolve($device)->sync($device))->toBe(4);
    expect(AttendanceRawMovement::query()->where('device_id', $device->id)->orderBy('occurred_at')->get()->pluck('raw_payload')->all())
        ->toBe([
            ['employee_number' => 'DEMO-1', 'external_event_id' => 'demo-fingerprint', 'verification_method' => 'fingerprint'],
            ['employee_number' => 'DEMO-2', 'external_event_id' => 'demo-face', 'verification_method' => 'face_id'],
            ['employee_number' => 'DEMO-3', 'external_event_id' => 'demo-card', 'verification_method' => 'rfid_card'],
            ['employee_number' => 'DEMO-4', 'external_event_id' => 'demo-pin', 'verification_method' => 'pin'],
        ]);
});

test('repeating the sync does not duplicate movements, even without external ids', function () {
    $device = pullDevice();
    FakeLogTransport::$records = [
        ['employee_number' => 'E-1', 'occurred_at' => '2026-03-01 08:00:00', 'external_event_id' => 'x1'],
        ['employee_number' => 'E-2', 'occurred_at' => '2026-03-01 08:01:00'],
    ];
    $connector = app(AttendanceConnectorRegistry::class)->resolve($device);

    expect($connector->sync($device))->toBe(2);
    expect($connector->sync($device))->toBe(0);
    expect(AttendanceRawMovement::where('device_id', $device->id)->count())->toBe(2);
});

test('malformed records are skipped without aborting the batch', function () {
    $device = pullDevice();
    FakeLogTransport::$records = [
        ['employee_number' => '', 'occurred_at' => '2026-03-01 08:00:00'],
        ['employee_number' => 'E-1', 'occurred_at' => 'not-a-date'],
        ['employee_number' => 'E-1'],
        ['employee_number' => 'E-9', 'occurred_at' => '2026-03-01 09:00:00', 'external_event_id' => 'ok'],
    ];

    expect(app(AttendanceConnectorRegistry::class)->resolve($device)->sync($device))->toBe(1);
});

test('records for unknown employees are kept unresolved, and employees of other companies are never matched', function () {
    $device = pullDevice();
    $other = Company::factory()->create();
    Employee::factory()->create(['company_id' => $other->id, 'employee_number' => 'E-77']);
    FakeLogTransport::$records = [['employee_number' => 'E-77', 'occurred_at' => '2026-03-01 08:00:00', 'external_event_id' => 'z']];

    app(AttendanceConnectorRegistry::class)->resolve($device)->sync($device);

    $row = AttendanceRawMovement::where('external_event_id', 'z')->first();
    expect($row->employee_id)->toBeNull()->and($row->company_id)->toBe($device->company_id);
});

test('a transport failure flags the device needs_review, rethrows for retry, and never logs the secret', function () {
    $device = pullDevice();
    FakeLogTransport::$failWith = 'connection timed out';
    Log::spy();

    expect(fn () => (new SyncAttendanceDeviceJob($device->id))->handle(app(AttendanceConnectorRegistry::class)))
        ->toThrow(DeviceTransportException::class);

    expect($device->fresh()->status)->toBe('needs_review');
    Log::shouldHaveReceived('warning')->withArgs(fn ($msg, $ctx) => ! str_contains(json_encode($ctx), 'S3CRET'))->once();
    expect((new SyncAttendanceDeviceJob($device->id))->tries)->toBe(3);
});

test('an unregistered connector fails loudly instead of falling back to manual', function () {
    $device = AttendanceDevice::factory()->create(['status' => 'active', 'integration_config' => ['connector' => 'unknown-vendor']]);

    expect(fn () => app(AttendanceConnectorRegistry::class)->resolve($device))->toThrow(UnsupportedConnectorException::class);
    expect(fn () => (new SyncAttendanceDeviceJob($device->id))->handle(app(AttendanceConnectorRegistry::class)))->toThrow(UnsupportedConnectorException::class);
    expect($device->fresh()->status)->toBe('needs_review');
});

test('the second sync reads incrementally from the newest stored movement with an overlap window', function () {
    $device = pullDevice();
    FakeLogTransport::$records = [['employee_number' => 'E-1', 'occurred_at' => '2026-03-01 10:00:00+00:00', 'external_event_id' => 'i1']];
    $connector = app(AttendanceConnectorRegistry::class)->resolve($device);
    $connector->sync($device);
    $connector->sync($device);

    expect(FakeLogTransport::$lastSince->utc()->format('Y-m-d H:i'))->toBe('2026-03-01 09:00');
});

test('the scheduler command queues only active pull devices', function () {
    Queue::fake();
    $pull = pullDevice();
    AttendanceDevice::factory()->create(['status' => 'active', 'integration_config' => null]);
    AttendanceDevice::factory()->create(['company_id' => $pull->company_id, 'status' => 'stopped', 'integration_config' => ['connector' => 'fake']]);

    $this->artisan('attendance:sync-devices')->assertSuccessful();

    Queue::assertPushed(SyncAttendanceDeviceJob::class, 1);
    Queue::assertPushed(SyncAttendanceDeviceJob::class, fn ($job) => $job->attendanceDeviceId === $pull->id);
});

test('manual devices keep the documented no-op manual connector', function () {
    $device = AttendanceDevice::factory()->create(['integration_config' => null]);

    expect(app(AttendanceConnectorRegistry::class)->resolve($device)->sync($device))->toBe(0);
});
