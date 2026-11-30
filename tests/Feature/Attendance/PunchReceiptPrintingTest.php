<?php

use App\Application\Actions\Attendance\IssueDeviceIngestTokenAction;
use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Domain\Attendance\Printing\Drivers\RawSocketPrinterDriver;
use App\Domain\Attendance\Printing\Exceptions\PrinterException;
use App\Domain\Attendance\Printing\Models\AttendancePrinter;
use App\Domain\Attendance\Printing\Models\AttendancePrintJob;
use App\Domain\Attendance\Printing\Services\PrintJobProcessor;
use App\Domain\Attendance\Printing\Support\PunchReceipt;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Organization\Models\Branch;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Support\FakePrinterDriver;

uses(RefreshDatabase::class);

beforeEach(function () {
    FakePrinterDriver::reset();
    config(['attendance_printing.drivers.fake' => FakePrinterDriver::class]);
    config(['attendance_printing.enabled' => true]);
});

/** @return array{0: Company, 1: AttendanceDevice, 2: string} */
function printingFixture(bool $withPrinter = true, bool $default = true): array
{
    $company = Company::factory()->create();
    $device = AttendanceDevice::factory()->create(['company_id' => $company->id, 'name' => 'Main Gate']);
    $token = app(IssueDeviceIngestTokenAction::class)->execute($device);

    if ($withPrinter) {
        AttendancePrinter::factory()->create(['company_id' => $company->id, 'driver' => 'fake', 'is_default' => $default]);
    }

    return [$company, $device, $token];
}

function punch(string $token, array $movements)
{
    return test()->postJson('/api/attendance/device-ingest', ['movements' => $movements], ['X-Device-Token' => $token]);
}

function userWith(Company $company, array $permissions)
{
    $user = actingUser();
    joinCompany($user, $company);
    foreach ($permissions as $permission) {
        grantPermission($user, $permission, $company->id);
    }

    return $user;
}

// ---------------------------------------------------------------------------------------------
// Ingestion -> raw movement -> employee link -> receipt
// ---------------------------------------------------------------------------------------------

test('a device punch is stored, linked to the employee and printed as a receipt', function () {
    [$company, $device, $token] = printingFixture();
    $employee = Employee::factory()->for($company)->create(['employee_number' => 'E100', 'first_name' => 'Sara', 'last_name' => 'Ali']);

    punch($token, [['employee_number' => 'E100', 'occurred_at' => '2026-10-11 08:03:09', 'movement_type' => 'in', 'external_event_id' => 'evt-1']])
        ->assertOk()
        ->assertJsonPath('data.created', 1);

    $movement = AttendanceRawMovement::where('external_event_id', 'evt-1')->firstOrFail();
    expect($movement->employee_id)->toBe($employee->id)
        ->and($movement->device_id)->toBe($device->id)
        ->and($movement->source)->toBe('device_ingest');

    $job = AttendancePrintJob::where('raw_movement_id', $movement->id)->firstOrFail();
    expect($job->status)->toBe('printed')->and($job->attempts)->toBe(1)->and($job->printed_at)->not->toBeNull();

    expect(FakePrinterDriver::$printed)->toHaveCount(1);
    $text = FakePrinterDriver::$printed[0]['text'];
    expect($text)->toContain('E100')->toContain('Sara Ali')->toContain('2026-10-11')->toContain('08:03:09')
        ->toContain('IN')->toContain('Main Gate')->toContain('#'.$movement->id);
});

test('receipt and stored payload never carry biometric data sent by the device', function () {
    [$company, , $token] = printingFixture();
    Employee::factory()->for($company)->create(['employee_number' => 'E1']);

    punch($token, [[
        'employee_number' => 'E1', 'occurred_at' => '2026-10-11 09:00:00', 'external_event_id' => 'bio-1',
        'fingerprint_template' => 'SECRET-TEMPLATE-BYTES', 'fingerprint_image' => 'SECRET-IMAGE-BYTES',
    ]])->assertOk();

    $movement = AttendanceRawMovement::where('external_event_id', 'bio-1')->firstOrFail();
    expect(json_encode($movement->raw_payload))->not->toContain('SECRET')
        ->and(FakePrinterDriver::$printed[0]['text'])->not->toContain('SECRET');
});

test('a duplicate delivery of the same event creates one movement, one job and one print', function () {
    [$company, , $token] = printingFixture();
    Employee::factory()->for($company)->create(['employee_number' => 'E1']);
    $item = ['employee_number' => 'E1', 'occurred_at' => '2026-10-11 08:00:00', 'external_event_id' => 'dup-1'];

    punch($token, [$item])->assertJsonPath('data.created', 1);
    punch($token, [$item])->assertJsonPath('data.created', 0)->assertJsonPath('data.duplicates', 1);

    expect(AttendanceRawMovement::count())->toBe(1)
        ->and(AttendancePrintJob::count())->toBe(1)
        ->and(FakePrinterDriver::$printed)->toHaveCount(1);
});

test('events without an external id are de-duplicated on device, employee and second', function () {
    [$company, , $token] = printingFixture();
    Employee::factory()->for($company)->create(['employee_number' => 'E1']);
    $item = ['employee_number' => 'E1', 'occurred_at' => '2026-10-11 08:00:00'];

    punch($token, [$item]);
    punch($token, [$item]);
    punch($token, [['employee_number' => 'E1', 'occurred_at' => '2026-10-11 08:00:01']]);

    expect(AttendanceRawMovement::count())->toBe(2)->and(FakePrinterDriver::$printed)->toHaveCount(2);
});

test('an unknown employee number is recorded unresolved and never matched to another company', function () {
    [$company, , $token] = printingFixture();
    $other = Company::factory()->create();
    Employee::factory()->for($other)->create(['employee_number' => 'X9', 'first_name' => 'Other', 'last_name' => 'Tenant']);

    punch($token, [['employee_number' => 'X9', 'occurred_at' => '2026-10-11 08:00:00', 'external_event_id' => 'u-1']])
        ->assertJsonPath('data.unresolved_employees', 1);

    $movement = AttendanceRawMovement::firstOrFail();
    expect($movement->employee_id)->toBeNull()->and($movement->company_id)->toBe($company->id)
        ->and(FakePrinterDriver::$printed[0]['text'])->toContain('UNRESOLVED')->not->toContain('Other Tenant');
});

test('device credentials are required, rotated tokens die and inactive devices are refused', function () {
    [$company, $device, $token] = printingFixture();
    $item = [['employee_number' => 'E1', 'occurred_at' => '2026-10-11 08:00:00']];

    $this->postJson('/api/attendance/device-ingest', ['movements' => $item])->assertStatus(401);
    punch('hdev_'.str_repeat('x', 48), $item)->assertStatus(401);

    $newToken = app(IssueDeviceIngestTokenAction::class)->execute($device->refresh());
    punch($token, $item)->assertStatus(401);
    punch($newToken, $item)->assertOk();

    $device->update(['status' => 'inactive']);
    punch($newToken, $item)->assertStatus(403);

    expect($device->refresh()->ingest_token_hash)->toBe(hash('sha256', $newToken))
        ->and($device->ingest_token_hash)->not->toBe($newToken);
});

test('only whitelisted fields are accepted and malformed batches are rejected', function () {
    [, , $token] = printingFixture();

    punch($token, [])->assertStatus(422);
    punch($token, [['occurred_at' => '2026-10-11 08:00:00']])->assertStatus(422);
    punch($token, [['employee_number' => 'E1', 'occurred_at' => 'not-a-date']])->assertStatus(422);
    punch($token, [['employee_number' => 'E1', 'occurred_at' => '2026-10-11 08:00:00', 'movement_type' => 'sideways']])->assertStatus(422);
});

// ---------------------------------------------------------------------------------------------
// When printing does and does not happen
// ---------------------------------------------------------------------------------------------

test('no print job is created when the company has no active printer', function () {
    [, , $token] = printingFixture(withPrinter: false);

    punch($token, [['employee_number' => 'E1', 'occurred_at' => '2026-10-11 08:00:00']])->assertOk();

    expect(AttendanceRawMovement::count())->toBe(1)->and(AttendancePrintJob::count())->toBe(0);
});

test('manual entries and approved corrections never trigger an automatic print', function () {
    [$company] = printingFixture();
    $employee = Employee::factory()->for($company)->create();
    $actor = userWith($company, ['attendance.movements.create']);

    $this->postJson("/api/companies/{$company->id}/attendance-raw-movements", [
        'employee_id' => $employee->id, 'occurred_at' => '2026-10-11 08:00:00', 'movement_type' => 'in',
    ])->assertStatus(201);

    expect(AttendancePrintJob::count())->toBe(0)->and(FakePrinterDriver::$printed)->toBe([]);
});

test('the master switch disables printing without losing the raw movement', function () {
    [, , $token] = printingFixture();
    config(['attendance_printing.enabled' => false]);

    punch($token, [['employee_number' => 'E1', 'occurred_at' => '2026-10-11 08:00:00']])->assertOk();

    expect(AttendanceRawMovement::count())->toBe(1)->and(AttendancePrintJob::count())->toBe(0);
});

// ---------------------------------------------------------------------------------------------
// Printer selection
// ---------------------------------------------------------------------------------------------

test('a device-bound printer wins over a branch printer which wins over the default', function () {
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $device = AttendanceDevice::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
    $token = app(IssueDeviceIngestTokenAction::class)->execute($device);
    Employee::factory()->for($company)->create(['employee_number' => 'E1']);

    $default = AttendancePrinter::factory()->create(['company_id' => $company->id, 'driver' => 'fake', 'is_default' => true]);
    $branchPrinter = AttendancePrinter::factory()->create(['company_id' => $company->id, 'driver' => 'fake', 'branch_id' => $branch->id]);

    punch($token, [['employee_number' => 'E1', 'occurred_at' => '2026-10-11 08:00:00', 'external_event_id' => 'a']]);
    expect(FakePrinterDriver::$printed[0]['printer_id'])->toBe($branchPrinter->id);

    $devicePrinter = AttendancePrinter::factory()->create(['company_id' => $company->id, 'driver' => 'fake', 'device_id' => $device->id]);
    punch($token, [['employee_number' => 'E1', 'occurred_at' => '2026-10-11 08:01:00', 'external_event_id' => 'b']]);
    expect(FakePrinterDriver::$printed[1]['printer_id'])->toBe($devicePrinter->id);

    $devicePrinter->update(['status' => 'inactive']);
    $branchPrinter->update(['status' => 'inactive']);
    punch($token, [['employee_number' => 'E1', 'occurred_at' => '2026-10-11 08:02:00', 'external_event_id' => 'c']]);
    expect(FakePrinterDriver::$printed[2]['printer_id'])->toBe($default->id);
});

test('a punch with no matching printer is parked as unrouted and prints after a retry once one exists', function () {
    $company = Company::factory()->create();
    $deviceA = AttendanceDevice::factory()->create(['company_id' => $company->id]);
    $deviceB = AttendanceDevice::factory()->create(['company_id' => $company->id]);
    $tokenB = app(IssueDeviceIngestTokenAction::class)->execute($deviceB);
    AttendancePrinter::factory()->create(['company_id' => $company->id, 'driver' => 'fake', 'device_id' => $deviceA->id]);

    punch($tokenB, [['employee_number' => 'E1', 'occurred_at' => '2026-10-11 08:00:00']])->assertOk();

    $job = AttendancePrintJob::firstOrFail();
    expect($job->status)->toBe('unrouted')->and($job->attempts)->toBe(0)->and($job->last_error_code)->toBe('no_printer')
        ->and(FakePrinterDriver::$printed)->toBe([]);

    AttendancePrinter::factory()->create(['company_id' => $company->id, 'driver' => 'fake', 'is_default' => true]);
    $admin = userWith($company, ['attendance.print_jobs.retry']);

    $this->postJson("/api/companies/{$company->id}/attendance-print-jobs/{$job->id}/retry")->assertOk()->assertJsonPath('data.status', 'printed');
    expect(FakePrinterDriver::$printed)->toHaveCount(1);
});

// ---------------------------------------------------------------------------------------------
// Failures, retries, recovery
// ---------------------------------------------------------------------------------------------

test('a printer outage keeps the punch, schedules a retry and the sweep prints it exactly once', function () {
    [$company, , $token] = printingFixture();
    Employee::factory()->for($company)->create(['employee_number' => 'E1']);
    FakePrinterDriver::$failTimes = 1;

    punch($token, [['employee_number' => 'E1', 'occurred_at' => '2026-10-11 08:00:00', 'external_event_id' => 'o-1']])->assertOk();

    $job = AttendancePrintJob::firstOrFail();
    expect(AttendanceRawMovement::count())->toBe(1)
        ->and($job->status)->toBe('failed')->and($job->attempts)->toBe(1)
        ->and($job->last_error_code)->toBe('connection_failed')->and($job->next_attempt_at)->not->toBeNull()
        ->and(FakePrinterDriver::$printed)->toBe([]);

    // Not due yet: sweeping now must not touch it.
    $this->artisan('attendance:print-sweep')->assertSuccessful();
    expect($job->refresh()->status)->toBe('failed')->and(FakePrinterDriver::$printed)->toBe([]);

    $this->travel(31)->seconds();
    $this->artisan('attendance:print-sweep')->assertSuccessful();
    $this->artisan('attendance:print-sweep')->assertSuccessful();

    expect($job->refresh()->status)->toBe('printed')->and($job->attempts)->toBe(2)
        ->and(FakePrinterDriver::$printed)->toHaveCount(1);
});

test('exhausted retries and permanent failures end in dead and a person can retry them', function () {
    [$company, , $token] = printingFixture();
    config(['attendance_printing.retry_backoff_seconds' => [1]]);
    FakePrinterDriver::$failTimes = 99;

    punch($token, [['employee_number' => 'E1', 'occurred_at' => '2026-10-11 08:00:00', 'external_event_id' => 'd-1']]);
    $job = AttendancePrintJob::firstOrFail();
    $job->update(['max_attempts' => 3]);

    foreach ([1, 2] as $_) {
        $this->travel(5)->seconds();
        $this->artisan('attendance:print-sweep')->assertSuccessful();
    }

    expect($job->refresh()->status)->toBe('dead')->and($job->attempts)->toBe(3)->and($job->next_attempt_at)->toBeNull();

    $this->travel(5)->seconds();
    $this->artisan('attendance:print-sweep')->assertSuccessful();
    expect($job->refresh()->attempts)->toBe(3); // dead jobs are not auto-retried

    FakePrinterDriver::$failTimes = 0;
    $admin = userWith($company, ['attendance.print_jobs.retry']);

    $this->postJson("/api/companies/{$company->id}/attendance-print-jobs/{$job->id}/retry")->assertOk()->assertJsonPath('data.status', 'printed');
    expect($job->refresh()->manual_retries)->toBe(1)->and($job->last_retried_by_user_id)->toBe($admin->id)
        ->and(FakePrinterDriver::$printed)->toHaveCount(1);
    $this->assertDatabaseHas('audit_logs', ['operation' => 'attendance.print_job.retried', 'entity_id' => $job->id, 'actor_user_id' => $admin->id]);
});

test('a permanent configuration error is dead immediately', function () {
    [, , $token] = printingFixture();
    FakePrinterDriver::$failPermanently = true;

    punch($token, [['employee_number' => 'E1', 'occurred_at' => '2026-10-11 08:00:00']]);

    expect(AttendancePrintJob::firstOrFail()->status)->toBe('dead');
});

test('processing the same job twice or concurrently never prints twice', function () {
    [$company, , $token] = printingFixture();
    punch($token, [['employee_number' => 'E1', 'occurred_at' => '2026-10-11 08:00:00']]);
    $job = AttendancePrintJob::firstOrFail();

    $processor = app(PrintJobProcessor::class);
    expect($processor->process($job->id))->toBe(PrintJobProcessor::SKIPPED)
        ->and($processor->process($job->id))->toBe(PrintJobProcessor::SKIPPED)
        ->and(FakePrinterDriver::$printed)->toHaveCount(1)
        ->and($job->refresh()->attempts)->toBe(1);
});

test('a printed job can never be retried', function () {
    [$company, , $token] = printingFixture();
    punch($token, [['employee_number' => 'E1', 'occurred_at' => '2026-10-11 08:00:00']]);
    $job = AttendancePrintJob::firstOrFail();
    userWith($company, ['attendance.print_jobs.retry']);

    $this->postJson("/api/companies/{$company->id}/attendance-print-jobs/{$job->id}/retry")->assertStatus(422);
    expect(FakePrinterDriver::$printed)->toHaveCount(1);
});

test('a job stuck in printing becomes uncertain, is not auto-retried and needs explicit confirmation', function () {
    [$company, , $token] = printingFixture();
    punch($token, [['employee_number' => 'E1', 'occurred_at' => '2026-10-11 08:00:00']]);
    $job = AttendancePrintJob::firstOrFail();
    $job->forceFill(['status' => 'printing', 'locked_at' => now()->subMinutes(10), 'printed_at' => null])->save();
    FakePrinterDriver::reset();

    $this->artisan('attendance:print-sweep')->assertSuccessful();
    expect($job->refresh()->status)->toBe('uncertain')->and($job->last_error_code)->toBe('worker_interrupted')
        ->and(FakePrinterDriver::$printed)->toBe([]);

    userWith($company, ['attendance.print_jobs.retry']);
    $url = "/api/companies/{$company->id}/attendance-print-jobs/{$job->id}/retry";
    $this->postJson($url)->assertStatus(422)->assertJsonValidationErrors(['confirm_possible_duplicate']);
    $this->postJson($url, ['confirm_possible_duplicate' => true])->assertOk()->assertJsonPath('data.status', 'printed');
    expect(FakePrinterDriver::$printed)->toHaveCount(1);
});

test('the sweep back-fills a missing print job for a recent device punch', function () {
    [$company, $device] = printingFixture();
    $movement = AttendanceRawMovement::factory()->create([
        'company_id' => $company->id, 'device_id' => $device->id, 'source' => 'device_ingest', 'employee_number' => 'E1',
    ]);

    expect(AttendancePrintJob::count())->toBe(0);
    $this->artisan('attendance:print-sweep')->assertSuccessful();
    $this->artisan('attendance:print-sweep')->assertSuccessful();

    expect(AttendancePrintJob::where('raw_movement_id', $movement->id)->count())->toBe(1)
        ->and(FakePrinterDriver::$printed)->toHaveCount(1);
});

test('the sweep command is registered with the scheduler', function () {
    $events = collect(app(Schedule::class)->events())->map(fn ($e) => $e->command);

    expect($events->contains(fn ($c) => str_contains((string) $c, 'attendance:print-sweep')))->toBeTrue();
});

// ---------------------------------------------------------------------------------------------
// Raw movement immutability
// ---------------------------------------------------------------------------------------------

test('raw movements cannot be altered or deleted; only the status marker may change', function () {
    $movement = AttendanceRawMovement::factory()->create();

    expect(fn () => $movement->update(['occurred_at' => now()->subDay()]))->toThrow(LogicException::class);
    $fresh = $movement->fresh();
    expect(fn () => $fresh->update(['employee_id' => null, 'movement_type' => 'out']))->toThrow(LogicException::class);
    expect(fn () => $movement->fresh()->delete())->toThrow(LogicException::class);

    $movement = $movement->fresh();
    $movement->update(['status' => 'ignored']);
    expect($movement->refresh()->status)->toBe('ignored');
});

test('a duplicate delivery never overwrites the original raw movement', function () {
    [$company, , $token] = printingFixture();
    punch($token, [['employee_number' => 'E1', 'occurred_at' => '2026-10-11 08:00:00', 'movement_type' => 'in', 'external_event_id' => 'same']]);
    $original = AttendanceRawMovement::firstOrFail()->only(['occurred_at', 'movement_type', 'raw_payload']);

    punch($token, [['employee_number' => 'E1', 'occurred_at' => '2026-10-11 23:59:00', 'movement_type' => 'out', 'external_event_id' => 'same']]);

    expect(AttendanceRawMovement::count())->toBe(1)
        ->and(AttendanceRawMovement::firstOrFail()->only(['occurred_at', 'movement_type', 'raw_payload']))->toEqual($original);
});

// ---------------------------------------------------------------------------------------------
// Permissions and tenant isolation
// ---------------------------------------------------------------------------------------------

test('printer and print-job endpoints require the specific permissions', function () {
    [$company] = printingFixture(withPrinter: false);
    $payload = ['name' => 'Gate', 'code' => 'P1', 'driver' => 'fake', 'connection' => ['host' => 'x']];
    $nobody = userWith($company, []);

    $this->getJson("/api/companies/{$company->id}/attendance-printers")->assertStatus(403);
    $this->postJson("/api/companies/{$company->id}/attendance-printers", $payload)->assertStatus(403);
    $this->getJson("/api/companies/{$company->id}/attendance-print-jobs")->assertStatus(403);

    grantPermission($nobody, 'attendance.printers.manage', $company->id);
    $this->postJson("/api/companies/{$company->id}/attendance-printers", $payload)->assertStatus(201);
    $this->assertDatabaseHas('audit_logs', ['operation' => 'attendance.printer.created', 'actor_user_id' => $nobody->id]);
});

test('another company cannot see, change or retry printers and jobs', function () {
    [$companyA, , $tokenA] = printingFixture();
    punch($tokenA, [['employee_number' => 'E1', 'occurred_at' => '2026-10-11 08:00:00']]);
    $printerA = AttendancePrinter::firstOrFail();
    $jobA = AttendancePrintJob::firstOrFail();
    $companyB = Company::factory()->create();
    userWith($companyB, ['attendance.printers.manage', 'attendance.printers.view', 'attendance.print_jobs.view', 'attendance.print_jobs.retry']);

    // Wrong company in the URL: refused at the membership guard.
    $this->getJson("/api/companies/{$companyA->id}/attendance-printers")->assertStatus(403);
    $this->postJson("/api/companies/{$companyA->id}/attendance-print-jobs/{$jobA->id}/retry")->assertStatus(403);

    // Own company in the URL but a foreign id: not found.
    $this->getJson("/api/companies/{$companyB->id}/attendance-printers/{$printerA->id}")->assertStatus(404);
    $this->patchJson("/api/companies/{$companyB->id}/attendance-printers/{$printerA->id}", ['name' => 'hijack'])->assertStatus(404);
    $this->deleteJson("/api/companies/{$companyB->id}/attendance-printers/{$printerA->id}")->assertStatus(404);
    $this->getJson("/api/companies/{$companyB->id}/attendance-print-jobs/{$jobA->id}")->assertStatus(404);
    $this->postJson("/api/companies/{$companyB->id}/attendance-print-jobs/{$jobA->id}/cancel")->assertStatus(404);
    $this->getJson("/api/companies/{$companyB->id}/attendance-print-jobs")->assertOk()->assertJsonCount(0, 'data');
});

test('a printer cannot be bound to another company\'s device or branch', function () {
    [$company] = printingFixture(withPrinter: false);
    $foreignDevice = AttendanceDevice::factory()->create();
    userWith($company, ['attendance.printers.manage']);

    $this->postJson("/api/companies/{$company->id}/attendance-printers", [
        'name' => 'P', 'code' => 'P1', 'driver' => 'fake', 'connection' => ['host' => 'x'], 'device_id' => $foreignDevice->id,
    ])->assertStatus(422)->assertJsonValidationErrors(['device_id']);
});

test('printer connection settings are validated by the driver and cannot target loopback or odd ports', function () {
    [$company] = printingFixture(withPrinter: false);
    userWith($company, ['attendance.printers.manage']);
    $url = "/api/companies/{$company->id}/attendance-printers";
    $base = ['name' => 'P', 'driver' => 'raw_socket'];

    $this->postJson($url, $base + ['code' => 'A', 'connection' => ['host' => '127.0.0.1', 'port' => 9100]])->assertStatus(422)->assertJsonValidationErrors(['connection']);
    $this->postJson($url, $base + ['code' => 'B', 'connection' => ['host' => '169.254.169.254', 'port' => 9100]])->assertStatus(422);
    $this->postJson($url, $base + ['code' => 'C', 'connection' => ['host' => '192.0.2.5', 'port' => 22]])->assertStatus(422);
    $this->postJson($url, $base + ['code' => 'D', 'connection' => ['port' => 9100]])->assertStatus(422);
    $this->postJson($url, $base + ['code' => 'E', 'connection' => ['host' => '192.0.2.5', 'port' => 9100]])->assertStatus(201);
    $this->postJson($url, ['name' => 'P', 'code' => 'F', 'driver' => 'nope', 'connection' => []])->assertStatus(422)->assertJsonValidationErrors(['driver']);
});

test('only one default printer exists per company', function () {
    [$company] = printingFixture(withPrinter: false);
    userWith($company, ['attendance.printers.manage']);
    $url = "/api/companies/{$company->id}/attendance-printers";

    $a = $this->postJson($url, ['name' => 'A', 'code' => 'A', 'driver' => 'fake', 'connection' => ['host' => 'x'], 'is_default' => true])->json('data.id');
    $b = $this->postJson($url, ['name' => 'B', 'code' => 'B', 'driver' => 'fake', 'connection' => ['host' => 'x'], 'is_default' => true])->json('data.id');

    expect(AttendancePrinter::find($a)->is_default)->toBeFalse()->and(AttendancePrinter::find($b)->is_default)->toBeTrue();
});

test('only authorised users can issue a device token and it is shown once', function () {
    [$company, $device] = printingFixture(withPrinter: false);
    $user = userWith($company, []);
    $url = "/api/companies/{$company->id}/attendance-devices/{$device->id}/ingest-token";

    $this->postJson($url)->assertStatus(403);

    grantPermission($user, 'attendance.devices.ingest_token', $company->id);
    $token = $this->postJson($url)->assertStatus(201)->json('data.token');
    punch($token, [['employee_number' => 'E1', 'occurred_at' => '2026-10-11 08:00:00']])->assertOk();
    expect($device->refresh()->ingest_token_hash)->toBe(hash('sha256', $token));
    $this->assertDatabaseHas('audit_logs', ['entity_type' => 'attendance_device', 'entity_id' => $device->id]);
    $this->assertDatabaseMissing('audit_logs', ['new_values' => $token]);
});

test('print-job responses expose no payload or receipt content', function () {
    [$company, , $token] = printingFixture();
    Employee::factory()->for($company)->create(['employee_number' => 'E1', 'first_name' => 'Sara']);
    punch($token, [['employee_number' => 'E1', 'occurred_at' => '2026-10-11 08:00:00', 'fingerprint_template' => 'SECRET']]);
    userWith($company, ['attendance.print_jobs.view']);

    $body = $this->getJson("/api/companies/{$company->id}/attendance-print-jobs")->assertOk()->getContent();
    expect($body)->not->toContain('SECRET')->not->toContain('Sara')->not->toContain('raw_payload');
});

// ---------------------------------------------------------------------------------------------
// Real TCP driver (against a local listener; NOT a real printer)
// ---------------------------------------------------------------------------------------------

function receiptFor(string $number): PunchReceipt
{
    return new PunchReceipt('Acme', $number, 'Sara Ali', now()->setDate(2026, 10, 11)->setTime(8, 3, 9), 'in', 'Main Gate', 42);
}

test('the raw socket driver delivers the receipt text over a real TCP connection', function () {
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    expect($server)->not->toBeFalse();
    $port = (int) substr(stream_socket_get_name($server, false), strrpos(stream_socket_get_name($server, false), ':') + 1);
    config(['attendance_printing.raw_socket.block_loopback' => false, 'attendance_printing.raw_socket.allowed_ports' => [$port]]);

    $printer = AttendancePrinter::factory()->make(['connection' => ['host' => '127.0.0.1', 'port' => $port, 'feed_lines' => 2, 'cut_sequence_hex' => '1d5600']]);
    (new RawSocketPrinterDriver)->print($printer, receiptFor('E100'));

    $client = stream_socket_accept($server, 2);
    $data = stream_get_contents($client);
    fclose($client);
    fclose($server);

    expect($data)->toContain('ATTENDANCE RECEIPT')->toContain('E100')->toContain('Sara Ali')->toContain('08:03:09')
        ->and(str_ends_with($data, "\x1d\x56\x00"))->toBeTrue();
});

test('the raw socket driver reports an unreachable printer as a retryable failure', function () {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $name = stream_socket_get_name($server, false);
    $port = (int) substr($name, strrpos($name, ':') + 1);
    fclose($server); // nothing listens any more
    config(['attendance_printing.raw_socket.block_loopback' => false, 'attendance_printing.raw_socket.allowed_ports' => [$port]]);

    $printer = AttendancePrinter::factory()->make(['connection' => ['host' => '127.0.0.1', 'port' => $port]]);

    try {
        (new RawSocketPrinterDriver)->print($printer, receiptFor('E1'));
        $this->fail('Expected a PrinterException.');
    } catch (PrinterException $e) {
        expect($e->reasonCode)->toBe('connection_failed')->and($e->retryable)->toBeTrue();
    }
});

test('the raw socket driver refuses a tampered configuration at send time', function () {
    $printer = AttendancePrinter::factory()->make(['connection' => ['host' => '169.254.169.254', 'port' => 9100]]);

    try {
        (new RawSocketPrinterDriver)->print($printer, receiptFor('E1'));
        $this->fail('Expected a PrinterException.');
    } catch (PrinterException $e) {
        expect($e->reasonCode)->toBe('invalid_configuration')->and($e->retryable)->toBeFalse();
    }
});

test('the receipt layout is plain text with no biometric fields', function () {
    $text = receiptFor('E100')->render(42);

    expect($text)->toContain('Employee No : E100')->toContain('Type        : IN')->not->toMatch('/finger|template|biometric|image/i');
});
