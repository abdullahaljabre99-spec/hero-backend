<?php

use App\Application\Actions\Leave\ApproveLeaveRequestAction;
use App\Application\Actions\Leave\SubmitLeaveRequestAction;
use App\Domain\Attendance\Models\AttendanceCorrectionRequest;
use App\Domain\Company\Models\Company;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\FinancialRequest\Models\FinancialRequestType;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveBalanceService;
use App\Domain\Notification\Models\Announcement;
use App\Domain\Notification\Models\UserNotification;
use App\Domain\Notification\Services\PermissionAudienceResolver;
use App\Domain\Notification\Services\NotificationDispatcher;
use App\Domain\Notification\Support\NotificationIntent;
use App\Domain\Organization\Models\Department;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

require_once __DIR__.'/SelfServiceTestHelpers.php';
require_once __DIR__.'/HrServiceTest.php';

function notes(int $userId)
{
    return UserNotification::withoutGlobalScopes()->where('recipient_user_id', $userId)->get();
}

it('keeps only users with an active permission grant in notification audiences', function () {
    $company = Company::factory()->create();
    $permission = 'hr_services.requests.review';
    $activeUser = lcUser($company, [$permission]);
    $inactiveOnlyUser = lcUser($company, [$permission]);
    $inactiveOnlyUser->roles()->firstOrFail()->update(['status' => 'inactive']);
    $mixedUser = lcUser($company, [$permission]);
    $roleToDisable = $mixedUser->roles()->firstOrFail();
    grantPermission($mixedUser, $permission, $company->id);
    $roleToDisable->update(['status' => 'inactive']);

    $recipients = app(PermissionAudienceResolver::class)->userIdsWithPermission($company->id, $permission);

    expect($recipients)->toContain($activeUser->id, $mixedUser->id)
        ->not->toContain($inactiveOnlyUser->id);
});

it('notifies reviewers (not the requester) when a service request is submitted, and the employee on each decision', function () {
    $c = Company::factory()->create();
    $item = hrItem($c, ['fields_schema' => []]);
    $me = lcEmployee($c);
    $requester = ssActor($c, null, $me);
    $reviewer = lcUser($c, hrPerms());
    $bystander = lcUser($c, ssPerms());

    ssAct($requester);
    $id = $this->postJson(ssUrl('service-requests'), ['service_catalog_item_id' => $item->id])->json('data.id');
    $this->postJson(ssUrl("service-requests/{$id}/submit"))->assertOk();

    expect(notes($reviewer->id)->pluck('event_type')->all())->toBe(['service_request.submitted'])
        ->and(notes($requester->id))->toBeEmpty()
        ->and(notes($bystander->id))->toBeEmpty();

    ssAct($reviewer);
    $this->postJson(hrUrl($c, "service-requests/{$id}/start-review"))->assertOk();
    $this->postJson(hrUrl($c, "service-requests/{$id}/approve"))->assertOk();
    expect(notes($requester->id)->pluck('event_type')->all())->toBe(['service_request.review_started', 'service_request.approved']);
});

it('notifies the employee when their leave is decided, through the existing leave action', function () {
    $c = Company::factory()->create();
    defineLeaveWorkflow($c);
    $me = lcEmployee($c);
    $user = ssActor($c, null, $me);
    $type = LeaveType::factory()->create(['company_id' => $c->id]);
    $svc = app(LeaveBalanceService::class);
    $svc->grantEntitlement($svc->findOrCreateAccount($c->id, $me->id, $type->id, now()->year), 21);
    $leave = app(SubmitLeaveRequestAction::class)->execute(
        $c->id, $me->id, $type->id, Carbon::parse(now()->year.'-11-10'), Carbon::parse(now()->year.'-11-11'), false, false, null, null, $user->id,
    );
    expect(notes($user->id))->toBeEmpty();   // submission is not echoed back

    app(ApproveLeaveRequestAction::class)->execute($c->id, $leave->id, 999);

    $n = notes($user->id);
    expect($n)->toHaveCount(1)->and($n[0]->event_type)->toBe('leave.approved')->and($n[0]->source_id)->toBe($leave->id);
});

it('notifies the employee about financial request and correction decisions', function () {
    $c = Company::factory()->create();
    $me = lcEmployee($c);
    $user = ssActor($c, null, $me);
    $fr = FinancialRequest::factory()->create([
        'company_id' => $c->id, 'employee_id' => $me->id,
        'financial_request_type_id' => FinancialRequestType::factory()->create(['company_id' => $c->id])->id,
    ]);
    $fr->forceFill(['status' => 'rejected'])->save();

    $corr = AttendanceCorrectionRequest::factory()->create(['company_id' => $c->id, 'employee_id' => $me->id, 'status' => 'submitted']);
    $corr->forceFill(['status' => 'approved'])->save();

    expect(notes($user->id)->pluck('event_type')->sort()->values()->all())->toBe(['attendance_correction.approved', 'financial_request.rejected']);
});

it('never delivers a notification to a user of another company', function () {
    $a = Company::factory()->create();
    $b = Company::factory()->create();
    $foreignUser = lcUser($b, ssPerms());

    $sent = app(NotificationDispatcher::class)->dispatch(
        new NotificationIntent($a->id, 'x.y', 'Hi'), [$foreignUser->id],
    );

    expect($sent)->toBe(0)->and(notes($foreignUser->id))->toBeEmpty();
});

it('is idempotent per recipient and dedupe key', function () {
    $c = Company::factory()->create();
    $user = ssActor($c);
    $dispatcher = app(NotificationDispatcher::class);
    $intent = new NotificationIntent($c->id, 'x.y', 'Hi', null, 's', 1, 'same-key');

    $dispatcher->dispatch($intent, [$user->id]);
    $dispatcher->dispatch($intent, [$user->id]);

    expect(notes($user->id))->toHaveCount(1);
});

it('lets a user read only their own notifications and mark them read', function () {
    $c = Company::factory()->create();
    $me = ssActor($c);
    $other = lcUser($c, ssPerms());
    $mine = UserNotification::withoutGlobalScopes()->create(['company_id' => $c->id, 'recipient_user_id' => $me->id, 'event_type' => 'a', 'title' => 'Mine']);
    $theirs = UserNotification::withoutGlobalScopes()->create(['company_id' => $c->id, 'recipient_user_id' => $other->id, 'event_type' => 'a', 'title' => 'Theirs']);
    ssAct($me);

    expect($this->getJson(ssUrl('notifications'))->assertOk()->json('data'))->toHaveCount(1);
    $this->getJson(ssUrl('notifications/unread-count'))->assertJsonPath('data.unread', 1);
    $this->postJson(ssUrl("notifications/{$theirs->id}/read"))->assertNotFound();
    $this->postJson(ssUrl("notifications/{$mine->id}/read"))->assertOk()->assertJsonPath('data.is_read', true);
    $this->getJson(ssUrl('notifications/unread-count'))->assertJsonPath('data.unread', 0);

    expect($theirs->fresh()->read_at)->toBeNull();
});

it('marks all of only my notifications read', function () {
    $c = Company::factory()->create();
    $me = ssActor($c);
    $other = lcUser($c, ssPerms());
    foreach ([$me, $me, $other] as $u) {
        UserNotification::withoutGlobalScopes()->create(['company_id' => $c->id, 'recipient_user_id' => $u->id, 'event_type' => 'a', 'title' => 't']);
    }
    ssAct($me);

    $this->postJson(ssUrl('notifications/read-all'))->assertJsonPath('data.marked_read', 2);
    expect(UserNotification::withoutGlobalScopes()->where('recipient_user_id', $other->id)->whereNull('read_at')->count())->toBe(1);
});

function announcers(Company $c)
{
    $hr = lcUser($c, ['announcements.view', 'announcements.manage']);

    return $hr;
}

it('publishes an announcement to all employees of the company only', function () {
    $a = Company::factory()->create();
    $b = Company::factory()->create();
    $u1 = lcUser($a, ssPerms(), lcEmployee($a));
    $u2 = lcUser($a, ssPerms(), lcEmployee($a));
    $leaver = lcUser($a, ssPerms(), lcEmployee($a, ['status' => 'terminated']));
    $foreign = lcUser($b, ssPerms(), lcEmployee($b));
    announcers($a);

    $this->postJson(hrUrl($a, 'announcements'), ['title' => 'Holiday', 'body' => 'Office closed', 'audience_type' => 'all'])
        ->assertCreated()->assertJsonPath('data.recipient_count', 2);

    expect(notes($u1->id))->toHaveCount(1)->and(notes($u2->id))->toHaveCount(1)
        ->and(notes($leaver->id))->toBeEmpty()->and(notes($foreign->id))->toBeEmpty();
});

it('publishes to selected groups and records the audience', function () {
    $c = Company::factory()->create();
    $dept = Department::factory()->create(['company_id' => $c->id]);
    $in = lcUser($c, ssPerms(), lcEmployee($c, ['department_id' => $dept->id]));
    $out = lcUser($c, ssPerms(), lcEmployee($c));
    $direct = lcUser($c, ssPerms(), $directEmp = lcEmployee($c));
    announcers($c);

    $id = $this->postJson(hrUrl($c, 'announcements'), [
        'title' => 'Dept notice', 'body' => 'b', 'audience_type' => 'selected', 'department_ids' => [$dept->id], 'employee_ids' => [$directEmp->id],
    ])->assertCreated()->assertJsonPath('data.recipient_count', 2)->json('data.id');

    expect(notes($in->id))->toHaveCount(1)->and(notes($direct->id))->toHaveCount(1)->and(notes($out->id))->toBeEmpty();
    $this->getJson(hrUrl($c, "announcements/{$id}"))->assertOk()->assertJsonCount(2, 'data.audiences');
});

it('validates announcement audiences and rejects another companys targets', function () {
    $a = Company::factory()->create();
    $b = Company::factory()->create();
    $foreignDept = Department::factory()->create(['company_id' => $b->id]);
    announcers($a);

    $this->postJson(hrUrl($a, 'announcements'), ['title' => 't', 'body' => 'b', 'audience_type' => 'selected'])->assertUnprocessable();
    $this->postJson(hrUrl($a, 'announcements'), ['title' => 't', 'body' => 'b', 'audience_type' => 'selected', 'department_ids' => [$foreignDept->id]])
        ->assertUnprocessable()->assertJsonValidationErrors('department_ids.0');
});

it('restricts announcements by permission and company, and keeps them immutable', function () {
    $a = Company::factory()->create();
    $b = Company::factory()->create();
    lcUser($a, ['announcements.view']);
    $this->getJson(hrUrl($a, 'announcements'))->assertOk();
    $this->postJson(hrUrl($a, 'announcements'), ['title' => 't', 'body' => 'b', 'audience_type' => 'all'])->assertForbidden();
    $this->getJson(hrUrl($b, 'announcements'))->assertForbidden();

    $row = Announcement::withoutGlobalScopes()->create(['company_id' => $a->id, 'title' => 't', 'body' => 'b', 'audience_type' => 'all', 'published_at' => now()]);
    expect(fn () => $row->update(['title' => 'x']))->toThrow(LogicException::class)->and(fn () => $row->delete())->toThrow(LogicException::class);
});

it('does not break the business operation if notification delivery fails', function () {
    $c = Company::factory()->create();
    $item = hrItem($c, ['fields_schema' => []]);
    ssActor($c);
    $this->app->bind(NotificationDispatcher::class, fn () => throw new RuntimeException('channel down'));
    $id = $this->postJson(ssUrl('service-requests'), ['service_catalog_item_id' => $item->id])->json('data.id');

    $this->postJson(ssUrl("service-requests/{$id}/submit"))->assertOk()->assertJsonPath('data.status', 'submitted');
});
