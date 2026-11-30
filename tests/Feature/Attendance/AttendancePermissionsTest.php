<?php

use App\Domain\Attendance\Models\AttendanceCorrectionRequest;
use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Attendance\Models\AttendanceException;
use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Domain\Company\Context\CompanyContext;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Shift\Models\Shift;
use App\Domain\Shift\Models\WorkSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

/**
 * Least-privilege matrix for Attendance + Shift (server side). Each row: HTTP method, URL template and the
 * ONE permission that must unlock it. Validation errors count as "past authorization"; 401/403 mean denied.
 */
function attendanceMatrix(): array
{
    return [
        ['GET', 'attendance-raw-movements', 'attendance.view'],
        ['POST', 'attendance-raw-movements', 'attendance.movements.create'],
        ['GET', 'attendance-daily-results', 'attendance.view'],
        ['POST', 'employees/{employee}/attendance-daily-results/calculate', 'attendance.results.calculate'],
        ['GET', 'attendance-exceptions', 'attendance.view'],
        ['POST', 'attendance-exceptions/{exception}/resolve', 'attendance.exceptions.resolve'],
        ['POST', 'employees/{employee}/attendance-corrections', 'attendance.corrections.manage'],
        ['POST', 'attendance-corrections/{correction}/approve', 'attendance.corrections.approve'],
        ['POST', 'attendance-corrections/{correction}/reject', 'attendance.corrections.approve'],
        ['POST', 'attendance-corrections/{correction}/apply', 'attendance.corrections.apply'],
        ['GET', 'attendance-devices', 'attendance.devices.view'],
        ['POST', 'attendance-devices', 'attendance.devices.manage'],
        ['PATCH', 'attendance-devices/{device}', 'attendance.devices.manage'],
        ['DELETE', 'attendance-devices/{device}', 'attendance.devices.manage'],
        ['POST', 'attendance-devices/{device}/sync', 'attendance.devices.manage'],
        ['GET', 'shifts', 'shifts.view'],
        ['POST', 'shifts', 'shifts.manage'],
        ['PATCH', 'shifts/{shift}', 'shifts.manage'],
        ['DELETE', 'shifts/{shift}', 'shifts.manage'],
        ['GET', 'work-schedules', 'shifts.view'],
        ['POST', 'work-schedules', 'shifts.manage'],
        ['PATCH', 'work-schedules/{schedule}', 'shifts.manage'],
        ['DELETE', 'work-schedules/{schedule}', 'shifts.manage'],
        ['GET', 'employees/{employee}/schedule-assignments', 'shifts.view'],
        ['POST', 'employees/{employee}/schedule-assignments', 'shifts.assignments.manage'],
    ];
}

function attendanceWorld(): array
{
    // One PHP process serves many "requests" here: drop the company context a previous request left bound
    // so route-model binding of this world's records is not scoped to a stale company (test artefact only).
    app()->forgetInstance(CompanyContext::class);
    $company = Company::factory()->create();
    $employee = Employee::factory()->for($company)->create();

    return [
        'company' => $company,
        'employee' => $employee,
        'exception' => AttendanceException::factory()->create(['company_id' => $company->id]),
        'correction' => AttendanceCorrectionRequest::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id]),
        'device' => AttendanceDevice::factory()->create(['company_id' => $company->id]),
        'shift' => Shift::factory()->for($company)->create(),
        'schedule' => WorkSchedule::factory()->create(['company_id' => $company->id]),
    ];
}

function attendanceUrl(array $w, string $template): string
{
    return "/api/companies/{$w['company']->id}/".str_replace(
        ['{employee}', '{exception}', '{correction}', '{device}', '{shift}', '{schedule}'],
        [$w['employee']->id, $w['exception']->id, $w['correction']->id, $w['device']->id, $w['shift']->id, $w['schedule']->id],
        $template,
    );
}

function attendanceMember(Company $company, array $permissions): User
{
    $user = User::factory()->create(['company_id' => $company->id]);
    foreach ($permissions as $permission) {
        grantPermission($user, $permission, $company->id);
    }

    return $user;
}

test('a plain company member is denied every attendance and shift endpoint, with no side effects', function () {
    $w = attendanceWorld();
    $this->actingAs(attendanceMember($w['company'], []), 'sanctum');

    foreach (attendanceMatrix() as [$method, $template, $permission]) {
        $this->json($method, attendanceUrl($w, $template), [])->assertStatus(403, "{$method} {$template} must be denied without {$permission}");
    }

    expect(AttendanceRawMovement::count())->toBe(0)->and(Shift::count())->toBe(1)->and(AttendanceDevice::count())->toBe(1);
});

test('each endpoint is unlocked by its own permission and by no other permission of the module', function () {
    foreach (attendanceMatrix() as [$method, $template, $permission]) {
        $w = attendanceWorld(); // fresh world per endpoint: DELETE etc. must not interfere
        $others = collect(attendanceMatrix())->pluck(2)->unique()->reject(fn ($p) => $p === $permission)
            // a read endpoint may legitimately also be unlocked by its matching "manage" permission
            ->reject(fn ($p) => $method === 'GET' && in_array($p, ['shifts.manage', 'attendance.devices.manage', 'attendance.corrections.manage', 'shifts.assignments.manage']))
            ->values()->all();

        // 1) every OTHER permission together must not unlock it (first: the next call may delete the record)
        app()->forgetInstance(CompanyContext::class);
        $this->actingAs(attendanceMember($w['company'], $others), 'sanctum');
        $got = $this->json($method, attendanceUrl($w, $template), [])->status();
        expect($got)->toBe(403, "{$method} {$template} must not be unlocked by other permissions (got {$got})");

        // 2) its own permission alone must get past authorization
        app()->forgetInstance(CompanyContext::class);
        $this->actingAs(attendanceMember($w['company'], [$permission]), 'sanctum');
        $status = $this->json($method, attendanceUrl($w, $template), [])->status();
        expect($status)->not->toBe(403, "{$method} {$template} should be allowed with {$permission}")->not->toBe(401);
    }
});

test('a user holding every permission in another company cannot reach this company', function () {
    $w = attendanceWorld();
    $other = Company::factory()->create();
    $spy = attendanceMember($other, array_unique(array_column(attendanceMatrix(), 2)));
    $this->actingAs($spy, 'sanctum');

    foreach (attendanceMatrix() as [$method, $template]) {
        $this->json($method, attendanceUrl($w, $template), [])->assertStatus(403);
    }

    expect(AttendanceRawMovement::count())->toBe(0)->and($w['shift']->fresh())->not->toBeNull();
});

test('a foreign company record under the user\'s own company URL is not found', function () {
    $w = attendanceWorld();
    $mine = attendanceWorld();
    $this->actingAs(attendanceMember($mine['company'], array_unique(array_column(attendanceMatrix(), 2))), 'sanctum');

    $base = "/api/companies/{$mine['company']->id}";
    $this->patchJson("{$base}/shifts/{$w['shift']->id}", ['name' => 'x'])->assertStatus(404);
    $this->patchJson("{$base}/attendance-devices/{$w['device']->id}", ['name' => 'x'])->assertStatus(404);
    $this->postJson("{$base}/attendance-corrections/{$w['correction']->id}/approve")->assertStatus(404);
    $this->postJson("{$base}/attendance-exceptions/{$w['exception']->id}/resolve", [])->assertStatus(404);
});

test('view permission cannot be used to forge a manual movement or change a shift', function () {
    $w = attendanceWorld();
    $this->actingAs(attendanceMember($w['company'], ['attendance.view', 'attendance.devices.view', 'shifts.view']), 'sanctum');

    $this->getJson(attendanceUrl($w, 'attendance-raw-movements'))->assertOk();
    $this->postJson(attendanceUrl($w, 'attendance-raw-movements'), [
        'employee_id' => $w['employee']->id, 'occurred_at' => '2026-10-11 08:00:00', 'movement_type' => 'in',
    ])->assertStatus(403);
    $this->patchJson(attendanceUrl($w, 'shifts/{shift}'), ['name' => 'hacked'])->assertStatus(403);

    expect(AttendanceRawMovement::count())->toBe(0)->and($w['shift']->fresh()->name)->not->toBe('hacked');
});

test('an authorised HR user can still enter a manual movement', function () {
    $w = attendanceWorld();
    $this->actingAs(attendanceMember($w['company'], ['attendance.movements.create']), 'sanctum');

    $this->postJson(attendanceUrl($w, 'attendance-raw-movements'), [
        'employee_id' => $w['employee']->id, 'occurred_at' => '2026-10-11 08:00:00', 'movement_type' => 'in',
    ])->assertStatus(201);
});

test('approving and applying a correction are separate permissions and the employee cannot decide their own', function () {
    $w = attendanceWorld();
    $approver = attendanceMember($w['company'], ['attendance.corrections.approve']);
    $applier = attendanceMember($w['company'], ['attendance.corrections.apply']);

    $this->actingAs($approver, 'sanctum');
    $this->postJson(attendanceUrl($w, 'attendance-corrections/{correction}/apply'))->assertStatus(403);
    $this->actingAs($applier, 'sanctum');
    $this->postJson(attendanceUrl($w, 'attendance-corrections/{correction}/approve'))->assertStatus(403);

    $owner = attendanceMember($w['company'], ['attendance.corrections.approve', 'attendance.corrections.apply']);
    $owner->update(['employee_id' => $w['employee']->id]);
    $this->actingAs($owner, 'sanctum');
    $this->postJson(attendanceUrl($w, 'attendance-corrections/{correction}/approve'))->assertStatus(403);
    $this->postJson(attendanceUrl($w, 'attendance-corrections/{correction}/apply'))->assertStatus(403);

    expect($w['correction']->fresh()->status)->toBe($w['correction']->status);
});

test('there is no bulk route and every attendance route is company-scoped', function () {
    $uris = collect(Route::getRoutes()->getRoutes())->map(fn ($r) => $r->uri())->filter(
        fn ($u) => preg_match('#attendance|shift|work-schedule|schedule-assign#', $u)
    );

    expect($uris->filter(fn ($u) => preg_match('#bulk|batch|import|mass#', $u)))->toBeEmpty();
    // Non-company-scoped ones: the device push endpoint (authenticates the DEVICE token) and the employee's own
    // self-service views, which are bound to the caller's own employee record, never to an id they supply.
    expect($uris->reject(fn ($u) => str_contains($u, 'companies/{company}') || str_starts_with($u, 'api/self-service/'))->values()->all())->toBe(['api/attendance/device-ingest']);
});

test('unauthenticated callers get 401 on every attendance and shift endpoint', function () {
    $w = attendanceWorld();

    foreach (attendanceMatrix() as [$method, $template]) {
        $this->json($method, attendanceUrl($w, $template), [])->assertStatus(401);
    }
});
