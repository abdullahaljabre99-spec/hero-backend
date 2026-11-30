<?php

use App\Domain\Attendance\Models\AttendanceCorrectionRequest;
use App\Domain\Attendance\Models\AttendanceDailyResult;
use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\EmployeeOrganizationHistory;
use App\Domain\Identity\Models\User;
use App\Domain\Lifecycle\Models\Contract;
use App\Domain\Lifecycle\Models\EmployeeDocument;
use App\Domain\Organization\Models\Branch;
use App\Domain\Overtime\Models\OvertimeAssignment;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

require_once __DIR__.'/SelfServiceTestHelpers.php';

it('requires authentication', function () {
    $this->getJson(ssUrl('profile'))->assertUnauthorized();
});

it('refuses a user without an employee link', function () {
    $company = Company::factory()->create();
    $user = lcUser($company, ssPerms(), null);

    $this->getJson(ssUrl('profile'))->assertForbidden()->assertJsonPath('error', 'self_service_no_employee_link');
});

it('cannot even store a user linked to an employee of another company (composite FK)', function () {
    $a = Company::factory()->create();
    $b = Company::factory()->create();
    $foreign = lcEmployee($b);

    expect(fn () => User::factory()->create(['company_id' => $a->id, 'employee_id' => $foreign->id]))
        ->toThrow(QueryException::class);
});

it('requires the capability permission', function () {
    $company = Company::factory()->create();
    ssActor($company, ['self_service.profile.view']);

    $this->getJson(ssUrl('profile'))->assertOk();
    $this->getJson(ssUrl('leave-balances'))->assertForbidden()->assertJsonPath('error', 'self_service_permission_denied');
    $this->getJson(ssUrl('payslips'))->assertForbidden();
});

it('shows the own profile without salary data', function () {
    $company = Company::factory()->create();
    $employee = lcEmployee($company, ['first_name' => 'Sara']);
    ssActor($company, null, $employee);

    $response = $this->getJson(ssUrl('profile'))->assertOk()->assertJsonPath('data.id', $employee->id);

    expect($response->json('data'))->not->toHaveKeys(['current_salary', 'salary_currency', 'company_id']);
});

it('ignores a client-supplied employee_id or company_id everywhere', function () {
    $company = Company::factory()->create();
    $other = lcEmployee($company, ['first_name' => 'Other']);
    $me = lcEmployee($company, ['first_name' => 'Me']);
    ssActor($company, null, $me);

    $this->getJson(ssUrl('profile').'?employee_id='.$other->id.'&company_id=999')
        ->assertOk()->assertJsonPath('data.id', $me->id);
});

it('lists only the own organization history', function () {
    $company = Company::factory()->create();
    $me = lcEmployee($company);
    $other = lcEmployee($company);
    foreach ([$me, $other] as $e) {
        EmployeeOrganizationHistory::create([
            'company_id' => $company->id, 'employee_id' => $e->id, 'effective_date' => '2026-01-01', 'reason' => 'x',
        ]);
    }
    ssActor($company, null, $me);

    $rows = $this->getJson(ssUrl('organization-history'))->assertOk()->json('data');
    expect($rows)->toHaveCount(1)->and($rows[0]['employee_id'])->toBe($me->id);
});

it('shows only own attendance and not the raw movements', function () {
    $company = Company::factory()->create();
    $me = lcEmployee($company);
    $other = lcEmployee($company);
    foreach ([$me, $other] as $e) {
        AttendanceDailyResult::factory()->create(['company_id' => $company->id, 'employee_id' => $e->id, 'date' => '2026-03-02']);
    }
    ssActor($company, null, $me);

    $rows = $this->getJson(ssUrl('attendance'))->assertOk()->json('data');
    expect($rows)->toHaveCount(1)->and($rows[0]['employee_id'])->toBe($me->id);
});

it('stores a geofenced test punch without retaining precise coordinates', function () {
    $company = Company::factory()->create();
    $branch = Branch::factory()->create([
        'company_id' => $company->id,
        'geofence_latitude' => 31.95,
        'geofence_longitude' => 35.91,
        'geofence_radius_meters' => 250,
    ]);
    $employee = lcEmployee($company, ['branch_id' => $branch->id]);
    ssActor($company, null, $employee);

    $response = $this->postJson(ssUrl('attendance/punch'), [
        'latitude' => 31.95,
        'longitude' => 35.91,
        'accuracy' => 10,
        'movement_type' => 'in',
        'external_event_id' => '00000000-0000-4000-8000-000000000001',
    ])->assertCreated();

    $movement = AttendanceRawMovement::query()->findOrFail($response->json('data.id'));
    expect($movement->source)->toBe('geolocation')
        ->and($movement->raw_payload['verification_method'])->toBe('geolocation')
        ->and($movement->raw_payload)->not->toHaveKeys(['latitude', 'longitude']);
});

it('rejects a geolocation punch outside the branch fence', function () {
    $company = Company::factory()->create();
    $branch = Branch::factory()->create([
        'company_id' => $company->id,
        'geofence_latitude' => 31.95,
        'geofence_longitude' => 35.91,
        'geofence_radius_meters' => 250,
    ]);
    $employee = lcEmployee($company, ['branch_id' => $branch->id]);
    ssActor($company, null, $employee);

    $this->postJson(ssUrl('attendance/punch'), [
        'latitude' => 32.5,
        'longitude' => 36.5,
        'accuracy' => 10,
        'movement_type' => 'in',
        'external_event_id' => '00000000-0000-4000-8000-000000000002',
    ])->assertUnprocessable();

    expect(AttendanceRawMovement::query()->where('source', 'geolocation')->exists())->toBeFalse();
});

it('submits an own attendance correction that enters the existing workflow as submitted', function () {
    $company = Company::factory()->create();
    $me = lcEmployee($company);
    $user = ssActor($company, null, $me);

    $this->postJson(ssUrl('attendance-corrections'), [
        'date' => '2026-03-02', 'correction_type' => 'add_in', 'new_time' => '2026-03-02 08:00:00', 'reason' => 'Forgot to punch',
        'employee_id' => 999, 'status' => 'approved', 'company_id' => 999,
    ])->assertCreated()->assertJsonPath('data.status', 'submitted')->assertJsonPath('data.employee_id', $me->id);

    expect(AttendanceCorrectionRequest::withoutGlobalScopes()->first()->requested_by_user_id)->toBe($user->id);
});

it('rejects a correction targeting another employee movement', function () {
    $company = Company::factory()->create();
    $other = lcEmployee($company);
    $movement = AttendanceRawMovement::factory()->create(['company_id' => $company->id, 'employee_id' => $other->id]);
    ssActor($company);

    $this->postJson(ssUrl('attendance-corrections'), [
        'date' => '2026-03-02', 'correction_type' => 'delete_duplicate', 'target_movement_id' => $movement->id, 'reason' => 'x',
    ])->assertUnprocessable()->assertJsonValidationErrors('target_movement_id');
});

it('shows only own documents and contracts and 404s on another employees document', function () {
    $company = Company::factory()->create();
    $me = lcEmployee($company);
    $other = lcEmployee($company);
    $mine = EmployeeDocument::factory()->create(['company_id' => $company->id, 'employee_id' => $me->id]);
    $theirs = EmployeeDocument::factory()->create(['company_id' => $company->id, 'employee_id' => $other->id]);
    Contract::factory()->create(['company_id' => $company->id, 'employee_id' => $other->id]);
    ssActor($company, null, $me);

    expect($this->getJson(ssUrl('documents'))->assertOk()->json('data'))->toHaveCount(1);
    $this->getJson(ssUrl("documents/{$mine->id}"))->assertOk();
    $this->getJson(ssUrl("documents/{$theirs->id}"))->assertNotFound();
    expect($this->getJson(ssUrl('contracts'))->assertOk()->json('data'))->toBeEmpty();
});

it('shows own overtime read-only', function () {
    $company = Company::factory()->create();
    $me = lcEmployee($company);
    $other = lcEmployee($company);
    foreach ([$me, $other] as $e) {
        OvertimeAssignment::factory()->create(['company_id' => $company->id, 'employee_id' => $e->id]);
    }
    ssActor($company, null, $me);

    expect($this->getJson(ssUrl('overtime-assignments'))->assertOk()->json('data'))->toHaveCount(1);
    $this->postJson(ssUrl('overtime-assignments'), [])->assertStatus(405);
});
