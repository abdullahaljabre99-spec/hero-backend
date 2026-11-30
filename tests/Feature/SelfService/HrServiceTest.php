<?php

use App\Domain\Company\Models\Company;
use App\Domain\HrService\Models\ServiceCatalogItem;
use App\Domain\HrService\Models\ServiceRequest;
use App\Domain\HrService\Models\ServiceRequestEvent;
use App\Domain\Identity\Models\User;
use App\Domain\Notification\Models\UserNotification;
use App\Domain\Organization\Models\Department;
use App\Domain\Workflow\Models\WorkflowInstance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

require_once __DIR__.'/SelfServiceTestHelpers.php';

function hrPerms(): array
{
    return ['hr_services.catalog.manage', 'hr_services.requests.view', 'hr_services.requests.review', 'hr_services.requests.decide', 'hr_services.requests.complete'];
}

function hrItem(Company $company, array $over = []): ServiceCatalogItem
{
    return ServiceCatalogItem::withoutGlobalScopes()->create($over + [
        'company_id' => $company->id, 'code' => 'salary-cert'.random_int(1, 99999), 'name' => 'Salary certificate',
        'fields_schema' => [
            ['key' => 'purpose', 'label' => 'Purpose', 'type' => 'string', 'required' => true],
            ['key' => 'copies', 'label' => 'Copies', 'type' => 'integer', 'required' => false],
            ['key' => 'lang', 'label' => 'Language', 'type' => 'select', 'required' => false, 'options' => ['en', 'ar']],
        ],
        'attachment_policy' => 'none', 'sla_hours' => 48, 'is_active' => true,
    ]);
}

function hrUrl(Company $c, string $p): string
{
    return "/api/companies/{$c->id}/{$p}";
}

it('lets HR manage the company catalog and keeps the code immutable', function () {
    $c = Company::factory()->create();
    lcUser($c, hrPerms());

    $id = $this->postJson(hrUrl($c, 'service-catalog-items'), [
        'code' => 'badge', 'name' => 'ID badge', 'attachment_policy' => 'optional', 'sla_hours' => 24,
        'fields_schema' => [['key' => 'reason', 'label' => 'Reason', 'type' => 'text', 'required' => true]],
    ])->assertCreated()->json('data.id');

    $this->postJson(hrUrl($c, 'service-catalog-items'), ['code' => 'badge', 'name' => 'dup'])->assertUnprocessable()->assertJsonValidationErrors('code');
    $this->patchJson(hrUrl($c, "service-catalog-items/{$id}"), ['code' => 'other'])->assertUnprocessable();
    $this->patchJson(hrUrl($c, "service-catalog-items/{$id}"), ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
});

it('validates catalog field definitions', function () {
    $c = Company::factory()->create();
    lcUser($c, hrPerms());

    $this->postJson(hrUrl($c, 'service-catalog-items'), [
        'code' => 'x', 'name' => 'X', 'fields_schema' => [['key' => 'a', 'label' => 'A', 'type' => 'select']],
    ])->assertUnprocessable();
    $this->postJson(hrUrl($c, 'service-catalog-items'), [
        'code' => 'y', 'name' => 'Y', 'responsible_department_id' => Department::factory()->create(['company_id' => Company::factory()->create()->id])->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('responsible_department_id');
});

it('denies catalog administration without the permission or across companies', function () {
    $a = Company::factory()->create();
    $b = Company::factory()->create();
    lcUser($a, []);
    $this->getJson(hrUrl($a, 'service-catalog-items'))->assertForbidden();

    lcUser($a, hrPerms());
    $this->getJson(hrUrl($b, 'service-catalog-items'))->assertForbidden();
    $this->postJson(hrUrl($b, 'service-catalog-items'), ['code' => 'z', 'name' => 'Z'])->assertForbidden();
});

it('shows employees only active catalog items of their own company', function () {
    $c = Company::factory()->create();
    hrItem($c, ['code' => 'a']);
    hrItem($c, ['code' => 'b', 'is_active' => false]);
    hrItem(Company::factory()->create(), ['code' => 'c']);
    ssActor($c);

    expect($this->getJson(ssUrl('services'))->assertOk()->json('data'))->toHaveCount(1);
});

it('runs the full request lifecycle: draft, submit, review, approve, complete with a timeline', function () {
    $c = Company::factory()->create();
    $item = hrItem($c);
    $me = lcEmployee($c);
    ssActor($c, null, $me);

    $id = $this->postJson(ssUrl('service-requests'), [
        'service_catalog_item_id' => $item->id, 'data' => ['purpose' => 'Bank'],
        'employee_id' => 999, 'status' => 'approved',
    ])->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.employee_id', $me->id)->json('data.id');

    $this->postJson(ssUrl("service-requests/{$id}/submit"))->assertOk()->assertJsonPath('data.status', 'submitted');
    expect(ServiceRequest::withoutGlobalScopes()->find($id)->due_at)->not->toBeNull();

    lcUser($c, hrPerms());
    $this->postJson(hrUrl($c, "service-requests/{$id}/start-review"))->assertOk()->assertJsonPath('data.status', 'under_review');
    $this->postJson(hrUrl($c, "service-requests/{$id}/approve"), ['reason' => 'ok'])->assertOk()->assertJsonPath('data.status', 'approved');
    $this->postJson(hrUrl($c, "service-requests/{$id}/complete"), ['notes' => 'Collected'])->assertOk()->assertJsonPath('data.status', 'completed');

    ssAct(User::where('employee_id', $me->id)->first());
    $events = collect($this->getJson(ssUrl("service-requests/{$id}"))->assertOk()->json('data.timeline'))->pluck('event_type')->all();
    expect($events)->toBe(['created', 'submitted', 'review_started', 'approved', 'completed']);
});

it('validates submitted data against the catalog fields and enforces required at submit', function () {
    $c = Company::factory()->create();
    $item = hrItem($c);
    ssActor($c);

    $this->postJson(ssUrl('service-requests'), ['service_catalog_item_id' => $item->id, 'data' => ['copies' => 'many']])->assertUnprocessable();
    $this->postJson(ssUrl('service-requests'), ['service_catalog_item_id' => $item->id, 'data' => ['lang' => 'fr']])->assertUnprocessable();
    $this->postJson(ssUrl('service-requests'), ['service_catalog_item_id' => $item->id, 'data' => ['injected' => 'x']])->assertUnprocessable();

    $id = $this->postJson(ssUrl('service-requests'), ['service_catalog_item_id' => $item->id, 'data' => ['copies' => 2]])->assertCreated()->json('data.id');
    $this->postJson(ssUrl("service-requests/{$id}/submit"))->assertUnprocessable();
    $this->patchJson(ssUrl("service-requests/{$id}"), ['data' => ['purpose' => 'Visa']])->assertOk();
    $this->postJson(ssUrl("service-requests/{$id}/submit"))->assertOk();
});

it('enforces the attachment policy with verified uploads only (F-11)', function () {
    Storage::fake('hr_private');
    $c = Company::factory()->create();
    $none = hrItem($c, ['code' => 'n', 'attachment_policy' => 'none']);
    $req = hrItem($c, ['code' => 'r', 'attachment_policy' => 'required', 'fields_schema' => []]);
    ssActor($c);
    $upload = fn () => $this->post(ssUrl('attachments'), ['file' => UploadedFile::fake()->createWithContent('proof.pdf', "%PDF-1.4\n%%EOF")], ['Accept' => 'application/json'])->assertStatus(201)->json('data.id');

    $this->postJson(ssUrl('service-requests'), ['service_catalog_item_id' => $none->id, 'attachment_id' => $upload()])
        ->assertStatus(422)->assertJsonPath('error', 'service_request_attachment_not_allowed');

    $id = $this->postJson(ssUrl('service-requests'), ['service_catalog_item_id' => $req->id])->assertCreated()->json('data.id');
    $this->postJson(ssUrl("service-requests/{$id}/submit"))->assertStatus(422)->assertJsonPath('error', 'service_request_attachment_required');

    // a client-supplied string is ignored and a foreign/unknown id is refused: neither satisfies "required"
    $this->patchJson(ssUrl("service-requests/{$id}"), ['attachment_reference' => 'proof.pdf'])->assertOk();
    $this->patchJson(ssUrl("service-requests/{$id}"), ['attachment_id' => 987654])->assertStatus(422)->assertJsonPath('error', 'invalid_attachment');
    $this->postJson(ssUrl("service-requests/{$id}/submit"))->assertStatus(422)->assertJsonPath('error', 'service_request_attachment_required');

    $this->patchJson(ssUrl("service-requests/{$id}"), ['attachment_id' => $upload()])->assertOk();
    $this->postJson(ssUrl("service-requests/{$id}/submit"))->assertOk();
});

it('refuses an inactive or foreign catalog item', function () {
    $c = Company::factory()->create();
    $inactive = hrItem($c, ['code' => 'i', 'is_active' => false, 'fields_schema' => []]);
    $foreign = hrItem(Company::factory()->create(), ['code' => 'f']);
    ssActor($c);

    $this->postJson(ssUrl('service-requests'), ['service_catalog_item_id' => $inactive->id])->assertStatus(422)->assertJsonPath('error', 'service_catalog_item_inactive');
    $this->postJson(ssUrl('service-requests'), ['service_catalog_item_id' => $foreign->id])->assertUnprocessable()->assertJsonValidationErrors('service_catalog_item_id');
});

it('keeps requests private: no other employee, other company or draft reaches them', function () {
    $c = Company::factory()->create();
    $item = hrItem($c, ['fields_schema' => []]);
    $me = lcEmployee($c);
    $other = lcEmployee($c);
    $theirs = ServiceRequest::withoutGlobalScopes()->create([
        'company_id' => $c->id, 'employee_id' => $other->id, 'service_catalog_item_id' => $item->id,
        'status' => 'draft', 'service_name' => 'S', 'attachment_policy' => 'none',
    ]);
    ssActor($c, null, $me);

    expect($this->getJson(ssUrl('service-requests'))->json('data'))->toBeEmpty();
    $this->getJson(ssUrl("service-requests/{$theirs->id}"))->assertNotFound();
    $this->patchJson(ssUrl("service-requests/{$theirs->id}"), ['data' => []])->assertNotFound();
    $this->postJson(ssUrl("service-requests/{$theirs->id}/submit"))->assertNotFound();
    $this->postJson(ssUrl("service-requests/{$theirs->id}/cancel"))->assertNotFound();

    lcUser($c, hrPerms());
    $this->getJson(hrUrl($c, "service-requests/{$theirs->id}"))->assertNotFound();   // drafts hidden from the HR queue
    expect($this->getJson(hrUrl($c, 'service-requests'))->json('data'))->toBeEmpty();
});

it('forbids handling your own request and requires the right permission per step', function () {
    $c = Company::factory()->create();
    $item = hrItem($c, ['fields_schema' => []]);
    $me = lcEmployee($c);
    $actor = ssActor($c, array_merge(ssPerms(), hrPerms()), $me);

    $id = $this->postJson(ssUrl('service-requests'), ['service_catalog_item_id' => $item->id])->json('data.id');
    $this->postJson(ssUrl("service-requests/{$id}/submit"))->assertOk();

    $this->postJson(hrUrl($c, "service-requests/{$id}/start-review"))->assertForbidden();
    $this->postJson(hrUrl($c, "service-requests/{$id}/approve"))->assertForbidden();

    lcUser($c, ['hr_services.requests.review']);
    $this->postJson(hrUrl($c, "service-requests/{$id}/start-review"))->assertOk();
    $this->postJson(hrUrl($c, "service-requests/{$id}/approve"))->assertForbidden();   // review != decide
    $this->postJson(hrUrl($c, "service-requests/{$id}/complete"))->assertForbidden();
});

it('routes a catalog service through its selected workflow and notifies each resolved approver', function () {
    $c = Company::factory()->create();
    $managerEmployee = lcEmployee($c);
    $requesterEmployee = lcEmployee($c, ['manager_id' => $managerEmployee->id]);
    $manager = lcUser($c, hrPerms(), $managerEmployee);
    $hr = lcUser($c, hrPerms());
    $requester = ssActor($c, null, $requesterEmployee);

    $definition = createWorkflowDefinitionWithSteps($c, [
        ['name' => 'Direct Manager', 'approver_strategy_type' => 'direct_manager'],
        ['name' => 'HR', 'approver_strategy_type' => 'hr', 'is_final_approval' => true],
    ]);
    $definition->update(['operation_type' => 'hr_service_request']);
    $definition->conditionSets->first()->steps()->where('step_order', 2)->first()
        ->update(['approver_strategy_config' => ['user_id' => $hr->id]]);

    ssAct($manager);
    $itemId = $this->postJson(hrUrl($c, 'service-catalog-items'), [
        'code' => 'workflow-service',
        'name' => 'Workflow service',
        'workflow_definition_id' => $definition->id,
    ])->assertCreated()
        ->assertJsonPath('data.workflow_definition_id', $definition->id)
        ->json('data.id');

    ssAct($requester);
    $requestId = $this->postJson(ssUrl('service-requests'), [
        'service_catalog_item_id' => $itemId,
    ])->assertCreated()->json('data.id');
    $submitted = $this->postJson(ssUrl("service-requests/{$requestId}/submit"))
        ->assertOk()
        ->assertJsonPath('data.status', 'submitted');

    $instanceId = $submitted->json('data.workflow_instance_id');
    expect($instanceId)->not->toBeNull();
    expect(WorkflowInstance::withoutGlobalScopes()->findOrFail($instanceId)->currentStep()->resolved_approver_user_id)
        ->toBe($manager->id);
    expect(UserNotification::withoutGlobalScopes()->where('recipient_user_id', $manager->id)
        ->where('event_type', 'workflow.step_assigned')->exists())->toBeTrue();

    ssAct($hr);
    $this->postJson(hrUrl($c, "service-requests/{$requestId}/approve"), ['expected_step_order' => 1])
        ->assertForbidden();
    expect(ServiceRequest::withoutGlobalScopes()->findOrFail($requestId)->status->value)->toBe('submitted');

    ssAct($manager);
    $this->postJson(hrUrl($c, "service-requests/{$requestId}/start-review"))->assertOk();
    $this->postJson(hrUrl($c, "service-requests/{$requestId}/approve"))
        ->assertUnprocessable()->assertJsonValidationErrors('expected_step_order');
    $this->postJson(hrUrl($c, "service-requests/{$requestId}/approve"), ['expected_step_order' => 1])
        ->assertOk()->assertJsonPath('data.status', 'under_review');

    expect(UserNotification::withoutGlobalScopes()->where('recipient_user_id', $hr->id)
        ->where('event_type', 'workflow.step_assigned')->exists())->toBeTrue();

    ssAct($hr);
    $this->postJson("/api/companies/{$c->id}/workflow-instances/{$instanceId}/approve", ['expected_step_order' => 2])
        ->assertOk()->assertJsonPath('data.status', 'approved');
    $this->postJson(hrUrl($c, "service-requests/{$requestId}/complete"))
        ->assertOk()->assertJsonPath('data.status', 'completed');

    $request = ServiceRequest::withoutGlobalScopes()->with('events')->findOrFail($requestId);
    expect($request->workflow_instance_id)->toBe($instanceId)
        ->and($request->events->pluck('event_type')->all())->toContain('approval_step_approved', 'approved', 'completed')
        ->and(WorkflowInstance::withoutGlobalScopes()->findOrFail($instanceId)->status->value)->toBe('approved');
});

it('rejects catalog workflows from another company or inactive definitions', function () {
    $c = Company::factory()->create();
    lcUser($c, hrPerms());
    $foreign = createWorkflowDefinitionWithSteps(Company::factory()->create(), [
        ['name' => 'HR', 'approver_strategy_type' => 'hr', 'is_final_approval' => true],
    ]);
    $inactive = createWorkflowDefinitionWithSteps($c, [
        ['name' => 'HR', 'approver_strategy_type' => 'hr', 'is_final_approval' => true],
    ]);
    $inactive->update(['status' => 'inactive']);

    foreach ([$foreign, $inactive] as $definition) {
        $this->postJson(hrUrl($c, 'service-catalog-items'), [
            'code' => 'invalid-workflow-'.$definition->id,
            'name' => 'Invalid workflow',
            'workflow_definition_id' => $definition->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('workflow_definition_id');
    }
});

it('keeps the service request and workflow synchronized through return, resubmit, and cancellation', function () {
    $c = Company::factory()->create();
    $managerEmployee = lcEmployee($c);
    $requesterEmployee = lcEmployee($c, ['manager_id' => $managerEmployee->id]);
    $manager = lcUser($c, hrPerms(), $managerEmployee);
    $requester = ssActor($c, null, $requesterEmployee);
    $definition = createWorkflowDefinitionWithSteps($c, [
        ['name' => 'Direct Manager', 'approver_strategy_type' => 'direct_manager', 'is_final_approval' => true],
    ]);
    $definition->update(['operation_type' => 'hr_service_request']);
    $item = hrItem($c, ['workflow_definition_id' => $definition->id, 'fields_schema' => []]);

    ssAct($requester);
    $requestId = $this->postJson(ssUrl('service-requests'), ['service_catalog_item_id' => $item->id])
        ->assertCreated()->json('data.id');
    $instanceId = $this->postJson(ssUrl("service-requests/{$requestId}/submit"))
        ->assertOk()->json('data.workflow_instance_id');

    ssAct($manager);
    $this->postJson("/api/companies/{$c->id}/workflow-instances/{$instanceId}/return", [
        'expected_step_order' => 1,
        'reason' => 'Please correct the request.',
    ])->assertOk()->assertJsonPath('data.status', 'returned');
    expect(ServiceRequest::withoutGlobalScopes()->findOrFail($requestId)->status->value)->toBe('returned');

    ssAct($requester);
    $this->postJson(ssUrl("service-requests/{$requestId}/submit"))->assertOk()->assertJsonPath('data.status', 'submitted');
    expect(WorkflowInstance::withoutGlobalScopes()->findOrFail($instanceId)->status->value)->toBe('pending_approval');

    $this->postJson("/api/companies/{$c->id}/workflow-instances/{$instanceId}/cancel", [
        'reason' => 'Requester withdrew the request.',
    ])->assertOk()->assertJsonPath('data.status', 'cancelled');
    expect(ServiceRequest::withoutGlobalScopes()->findOrFail($requestId)->status->value)->toBe('cancelled');
});

it('synchronizes a workflow rejection with the HR service request', function () {
    $c = Company::factory()->create();
    $managerEmployee = lcEmployee($c);
    $requesterEmployee = lcEmployee($c, ['manager_id' => $managerEmployee->id]);
    $manager = lcUser($c, hrPerms(), $managerEmployee);
    $requester = ssActor($c, null, $requesterEmployee);
    $definition = createWorkflowDefinitionWithSteps($c, [
        ['name' => 'Direct Manager', 'approver_strategy_type' => 'direct_manager', 'is_final_approval' => true],
    ]);
    $definition->update(['operation_type' => 'hr_service_request']);
    $item = hrItem($c, ['workflow_definition_id' => $definition->id, 'fields_schema' => []]);

    ssAct($requester);
    $requestId = $this->postJson(ssUrl('service-requests'), ['service_catalog_item_id' => $item->id])
        ->assertCreated()->json('data.id');
    $instanceId = $this->postJson(ssUrl("service-requests/{$requestId}/submit"))
        ->assertOk()->json('data.workflow_instance_id');

    ssAct($manager);
    $this->postJson("/api/companies/{$c->id}/workflow-instances/{$instanceId}/reject", [
        'expected_step_order' => 1,
        'reason' => 'The request does not meet the service criteria.',
    ])->assertOk()->assertJsonPath('data.status', 'rejected');

    expect(ServiceRequest::withoutGlobalScopes()->findOrFail($requestId)->status->value)->toBe('rejected');
});

it('enforces the state machine and requires reasons for reject and return', function () {
    $c = Company::factory()->create();
    $item = hrItem($c, ['fields_schema' => []]);
    ssActor($c);
    $id = $this->postJson(ssUrl('service-requests'), ['service_catalog_item_id' => $item->id])->json('data.id');
    $this->postJson(ssUrl("service-requests/{$id}/submit"))->assertOk();

    lcUser($c, hrPerms());
    $this->postJson(hrUrl($c, "service-requests/{$id}/approve"))->assertStatus(409)->assertJsonPath('error', 'service_request_invalid_transition');
    $this->postJson(hrUrl($c, "service-requests/{$id}/complete"))->assertStatus(409);
    $this->postJson(hrUrl($c, "service-requests/{$id}/start-review"))->assertOk();
    $this->postJson(hrUrl($c, "service-requests/{$id}/reject"), [])->assertUnprocessable();
    $this->postJson(hrUrl($c, "service-requests/{$id}/return"), [])->assertUnprocessable();
    $this->postJson(hrUrl($c, "service-requests/{$id}/reject"), ['reason' => 'Not eligible'])->assertOk()->assertJsonPath('data.status', 'rejected');
    $this->postJson(hrUrl($c, "service-requests/{$id}/approve"))->assertStatus(409);
});

it('returns a request for changes, lets the employee edit and resubmit, and keeps the SLA clock', function () {
    $c = Company::factory()->create();
    $item = hrItem($c, ['fields_schema' => [['key' => 'purpose', 'label' => 'Purpose', 'type' => 'string', 'required' => true]]]);
    $me = lcEmployee($c);
    $user = ssActor($c, null, $me);
    $id = $this->postJson(ssUrl('service-requests'), ['service_catalog_item_id' => $item->id, 'data' => ['purpose' => 'a']])->json('data.id');
    $this->postJson(ssUrl("service-requests/{$id}/submit"))->assertOk();
    $due = ServiceRequest::withoutGlobalScopes()->find($id)->due_at;

    lcUser($c, hrPerms());
    $this->postJson(hrUrl($c, "service-requests/{$id}/start-review"))->assertOk();
    $this->postJson(hrUrl($c, "service-requests/{$id}/return"), ['reason' => 'Be specific'])->assertOk()->assertJsonPath('data.status', 'returned');

    ssAct($user);
    $this->patchJson(ssUrl("service-requests/{$id}"), ['data' => ['purpose' => 'Visa application']])->assertOk();
    $this->postJson(ssUrl("service-requests/{$id}/submit"))->assertOk()->assertJsonPath('data.status', 'submitted');
    expect(ServiceRequest::withoutGlobalScopes()->find($id)->due_at->equalTo($due))->toBeTrue();
});

it('lets the employee cancel before a decision but not edit while under review or after approval', function () {
    $c = Company::factory()->create();
    $item = hrItem($c, ['fields_schema' => []]);
    $user = ssActor($c);
    $a = $this->postJson(ssUrl('service-requests'), ['service_catalog_item_id' => $item->id])->json('data.id');
    $b = $this->postJson(ssUrl('service-requests'), ['service_catalog_item_id' => $item->id])->json('data.id');
    foreach ([$a, $b] as $id) {
        $this->postJson(ssUrl("service-requests/{$id}/submit"))->assertOk();
    }

    lcUser($c, hrPerms());
    foreach ([$a, $b] as $id) {
        $this->postJson(hrUrl($c, "service-requests/{$id}/start-review"))->assertOk();
    }
    $this->postJson(hrUrl($c, "service-requests/{$b}/approve"))->assertOk();

    ssAct($user);
    $this->patchJson(ssUrl("service-requests/{$a}"), ['data' => []])->assertStatus(409)->assertJsonPath('error', 'service_request_not_editable');
    $this->postJson(ssUrl("service-requests/{$b}/cancel"))->assertStatus(409);
    $this->postJson(ssUrl("service-requests/{$a}/cancel"), ['cancellation_reason' => 'no longer needed'])->assertOk()->assertJsonPath('data.status', 'cancelled');
});

it('snapshots the catalog so later definition changes do not rewrite existing requests', function () {
    $c = Company::factory()->create();
    $item = hrItem($c);
    ssActor($c);
    $id = $this->postJson(ssUrl('service-requests'), ['service_catalog_item_id' => $item->id, 'data' => ['purpose' => 'x']])->json('data.id');

    lcUser($c, hrPerms());
    $this->patchJson(hrUrl($c, "service-catalog-items/{$item->id}"), ['name' => 'Renamed', 'fields_schema' => [['key' => 'z', 'label' => 'Z', 'type' => 'string']]])->assertOk();

    $stored = ServiceRequest::withoutGlobalScopes()->find($id);
    expect($stored->service_name)->toBe('Salary certificate')->and($stored->fields_snapshot[0]['key'])->toBe('purpose');
});

it('keeps request history append-only', function () {
    $c = Company::factory()->create();
    $item = hrItem($c, ['fields_schema' => []]);
    ssActor($c);
    $id = $this->postJson(ssUrl('service-requests'), ['service_catalog_item_id' => $item->id])->json('data.id');

    $event = ServiceRequestEvent::withoutGlobalScopes()->where('service_request_id', $id)->first();
    expect(fn () => $event->update(['notes' => 'tampered']))->toThrow(LogicException::class)
        ->and(fn () => $event->delete())->toThrow(LogicException::class);
});

it('flags overdue requests from the SLA without inventing a working calendar', function () {
    $c = Company::factory()->create();
    $item = hrItem($c, ['fields_schema' => [], 'sla_hours' => 1]);
    ssActor($c);
    $id = $this->postJson(ssUrl('service-requests'), ['service_catalog_item_id' => $item->id])->json('data.id');
    $this->postJson(ssUrl("service-requests/{$id}/submit"))->assertOk()->assertJsonPath('data.is_overdue', false);

    $this->travel(2)->hours();
    $this->getJson(ssUrl("service-requests/{$id}"))->assertJsonPath('data.is_overdue', true);
});
