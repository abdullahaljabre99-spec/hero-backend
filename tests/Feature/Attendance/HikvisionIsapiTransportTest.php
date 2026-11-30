<?php

use App\Domain\Attendance\Connectors\AttendanceConnectorRegistry;
use App\Domain\Attendance\Connectors\Hikvision\HikvisionIsapiTransport;
use App\Domain\Attendance\Exceptions\DeviceTransportException;
use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/*
| SIMULATION tests: the HTTP layer is faked with the request/response structure reported by developers
| for Hikvision ISAPI. They prove our handling (paging, dedupe, timezone, errors, secrecy), NOT that a
| physical Hikvision terminal behaves this way.
*/

function hikDevice(?Company $company = null, array $config = []): AttendanceDevice
{
    config(['attendance_integration.credentials.test_ref' => 'PW-NOT-LOGGED']);

    return AttendanceDevice::factory()->create([
        'company_id' => ($company ?? Company::factory()->create())->id,
        'status' => 'active',
        'integration_config' => array_merge([
            'connector' => 'hikvision_isapi', 'host' => '192.168.10.20', 'username' => 'admin',
            'password_ref' => 'test_ref', 'timezone' => 'Asia/Damascus',
        ], $config),
    ]);
}

function hikPage(array $items, string $status): array
{
    return ['AcsEvent' => ['searchID' => 'x', 'responseStatusStrg' => $status, 'numOfMatches' => count($items), 'InfoList' => $items]];
}

/**
 * Simulate the two-step HTTP Digest exchange required by Guzzle:
 * unauthenticated probe -> 401 Digest challenge -> authenticated response.
 * Queue entries represent authenticated responses, not probe responses.
 */
function fakeHikvisionResponses(array $responses): void
{
    Http::fake(function (Request $request) use (&$responses) {
        if (! $request->hasHeader('Authorization')) {
            return Http::response('', 401, [
                'WWW-Authenticate' => 'Digest realm="HERO-Test", nonce="hero-test-nonce", qop="auth"',
            ]);
        }

        return array_shift($responses)
            ?? Http::response('No response queued for authenticated Hikvision request.', 500);
    });
}

test('the connector is registered and resolves for a hikvision device', function () {
    $device = hikDevice();

    expect(config('attendance_integration.transports.hikvision_isapi'))->toBe(HikvisionIsapiTransport::class)
        ->and(app(AttendanceConnectorRegistry::class)->isPullDevice($device))->toBeTrue();
});

test('events are paged, mapped to employees, and stored with the device timezone applied', function () {
    $device = hikDevice();
    Employee::factory()->create(['company_id' => $device->company_id, 'employee_number' => '101']);
    fakeHikvisionResponses([
        Http::response(hikPage([['employeeNoString' => '101', 'time' => '2026-03-01T08:12:00+03:00', 'minor' => 75]], 'MORE')),
        Http::response(hikPage([['employeeNoString' => '101', 'time' => '2026-03-01T16:30:00+03:00', 'minor' => 75]], 'OK')),
    ]);

    $created = app(AttendanceConnectorRegistry::class)->resolve($device)->sync($device);

    expect($created)->toBe(2);
    Http::assertSentCount(4); // Two Digest exchanges, each with a probe and authenticated request.
    Http::assertSent(function (Request $request) {
        $cond = $request->data()['AcsEventCond'] ?? [];

        return str_contains($request->url(), '/ISAPI/AccessControl/AcsEvent?format=json')
            && $request->method() === 'POST'
            && ($cond['major'] ?? null) === 5 && ($cond['maxResults'] ?? null) === 30
            && isset($cond['searchID'], $cond['startTime'], $cond['endTime']);
    });
    $row = AttendanceRawMovement::where('device_id', $device->id)->orderBy('occurred_at')->first();
    expect($row->occurred_at->utc()->format('Y-m-d H:i'))->toBe('2026-03-01 05:12')
        ->and($row->employee_id)->not->toBeNull()
        ->and($row->company_id)->toBe($device->company_id);
});

test('the second page continues at the position after the first', function () {
    $device = hikDevice();
    fakeHikvisionResponses([
        Http::response(hikPage([['employeeNoString' => '1', 'time' => '2026-03-01T08:00:00+03:00'], ['employeeNoString' => '2', 'time' => '2026-03-01T08:01:00+03:00']], 'MORE')),
        Http::response(hikPage([], 'NO MORE')),
    ]);

    app(AttendanceConnectorRegistry::class)->resolve($device)->sync($device);

    $positions = [];
    Http::assertSent(function (Request $request) use (&$positions) {
        // The digest probe has no body; only collect the authenticated POST.
        if ($request->hasHeader('Authorization')) {
            $positions[] = $request->data()['AcsEventCond']['searchResultPosition'] ?? null;
        }

        return true;
    });
    expect($positions)->toBe([0, 2]);
});

test('repeating a poll never duplicates movements even though serialNo is ignored', function () {
    $device = hikDevice();
    $items = [['employeeNoString' => '101', 'time' => '2026-03-01T08:12:00+03:00', 'minor' => 75, 'serialNo' => 9]];
    fakeHikvisionResponses([
        Http::response(hikPage($items, 'OK')),
        Http::response(hikPage($items, 'OK')),
    ]);
    $connector = app(AttendanceConnectorRegistry::class)->resolve($device);

    $first = $connector->sync($device);
    $second = $connector->sync($device);

    expect($first)->toBe(1)->and($second)->toBe(0)
        ->and(AttendanceRawMovement::where('device_id', $device->id)->count())->toBe(1);
});

test('records missing an employee number or a time are skipped without aborting the batch', function () {
    $device = hikDevice();
    fakeHikvisionResponses([
        Http::response(hikPage([
            ['employeeNoString' => '', 'time' => '2026-03-01T08:00:00+03:00'],
            ['employeeNoString' => '7'],
            'garbage',
            ['employeeNoString' => '8', 'time' => '2026-03-01T09:00:00+03:00'],
        ], 'OK')),
    ]);

    expect(app(AttendanceConnectorRegistry::class)->resolve($device)->sync($device))->toBe(1);
});

test('the optional minor code is sent only when configured', function () {
    $device = hikDevice(null, ['minor' => 75]);
    fakeHikvisionResponses([Http::response(hikPage([], 'NO MATCH'))]);

    app(AttendanceConnectorRegistry::class)->resolve($device)->sync($device);

    Http::assertSent(fn (Request $r) => ($r->data()['AcsEventCond']['minor'] ?? null) === 75);
});

test('credential rejection, server errors and malformed bodies raise a transport exception without leaking secrets', function () {
    $device = hikDevice();

    foreach ([Http::response('denied', 401), Http::response('boom', 500), Http::response(['unexpected' => true], 200)] as $fake) {
        fakeHikvisionResponses([$fake]);
        try {
            app(AttendanceConnectorRegistry::class)->resolve($device)->sync($device);
            $this->fail('expected a transport exception');
        } catch (DeviceTransportException $e) {
            expect($e->getMessage())->not->toContain('PW-NOT-LOGGED')->and($e->getMessage())->not->toContain('192.168.10.20');
        }
    }
});

test('a connection failure is reported as a transport exception', function () {
    $device = hikDevice();
    Http::fake(fn () => throw new ConnectionException('cURL error: connect to 192.168.10.20 admin:PW-NOT-LOGGED'));

    try {
        app(AttendanceConnectorRegistry::class)->resolve($device)->sync($device);
        $this->fail('expected a transport exception');
    } catch (DeviceTransportException $e) {
        expect($e->getMessage())->not->toContain('PW-NOT-LOGGED')->and($e->getMessage())->not->toContain('192.168.10.20');
    }
});

test('a missing credential reference, a bad host and forbidden addresses are refused before any request', function () {
    Http::fake();

    foreach ([['password_ref' => 'nope'], ['host' => ''], ['host' => 'localhost'], ['host' => '127.0.0.1'], ['host' => '169.254.169.254'], ['host' => '::1'], ['host' => 'a b'], ['port' => 70000]] as $override) {
        $device = hikDevice(null, $override);
        expect(fn () => app(AttendanceConnectorRegistry::class)->resolve($device)->sync($device))->toThrow(DeviceTransportException::class);
    }

    Http::assertNothingSent();
});

test('movements are stored per company and one company cannot receive another company\'s device data', function () {
    $a = hikDevice();
    $b = hikDevice();
    Employee::factory()->create(['company_id' => $a->company_id, 'employee_number' => '101']);
    $other = Employee::factory()->create(['company_id' => $b->company_id, 'employee_number' => '101']);
    fakeHikvisionResponses([
        Http::response(hikPage([['employeeNoString' => '101', 'time' => '2026-03-01T08:12:00+03:00']], 'OK')),
    ]);

    app(AttendanceConnectorRegistry::class)->resolve($a)->sync($a);

    $row = AttendanceRawMovement::where('device_id', $a->id)->first();
    expect($row->company_id)->toBe($a->company_id)->and($row->employee_id)->not->toBe($other->id)
        ->and(AttendanceRawMovement::where('company_id', $b->company_id)->count())->toBe(0);
});
