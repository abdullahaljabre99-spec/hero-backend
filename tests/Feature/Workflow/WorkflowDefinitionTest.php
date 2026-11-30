<?php

use App\Domain\Company\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('a user with workflow.definitions.manage can create a definition with ordered steps', function () {
    $company = Company::factory()->create();
    $user = actingUser();
    $user->update(['company_id' => $company->id]);
    grantPermission($user, 'workflow.definitions.manage', $company->id);

    $response = $this->postJson("/api/companies/{$company->id}/workflow-definitions", validDefinitionPayload());

    $response->assertStatus(201);
    $response->assertJsonPath('data.operation_type', 'leave_request');
    $response->assertJsonCount(2, 'data.condition_sets.0.steps');
    $response->assertJsonPath('data.condition_sets.0.steps.0.step_order', 1);
});

test('custom workflow records do not require an operation type and are stored per company', function () {
    $company = Company::factory()->create();
    $user = actingUser();
    $user->update(['company_id' => $company->id]);
    grantPermission($user, 'workflow.definitions.manage', $company->id);

    $payload = validDefinitionPayload();
    unset($payload['operation_type']);
    $payload['name'] = 'سجل موافقات التجربة';
    $payload['condition_sets'][0]['steps'] = [
        ['step_order' => 1, 'name' => 'موافقة المدير', 'approver_strategy_type' => 'direct_manager'],
        ['step_order' => 2, 'name' => 'موافقة الموارد البشرية', 'approver_strategy_type' => 'hr', 'is_final_approval' => true],
    ];

    $response = $this->postJson("/api/companies/{$company->id}/workflow-definitions", $payload);

    $response->assertStatus(201)
        ->assertJsonPath('data.name', 'سجل موافقات التجربة')
        ->assertJsonCount(2, 'data.condition_sets.0.steps');

    $this->assertDatabaseHas('workflow_definitions', [
        'company_id' => $company->id,
        'name' => 'سجل موافقات التجربة',
        'status' => 'active',
    ]);
    $this->assertDatabaseCount('workflow_definition_steps', 2);
});

test('a definition without workflow.definitions.manage cannot be created', function () {
    $company = Company::factory()->create();
    $user = actingUser();
    $user->update(['company_id' => $company->id]);

    $this->postJson("/api/companies/{$company->id}/workflow-definitions", validDefinitionPayload())
        ->assertStatus(403);
});

test('duplicate step_order within a condition set is rejected', function () {
    $company = Company::factory()->create();
    $user = actingUser();
    $user->update(['company_id' => $company->id]);
    grantPermission($user, 'workflow.definitions.manage', $company->id);

    $payload = validDefinitionPayload();
    $payload['condition_sets'][0]['steps'][1]['step_order'] = 1; // duplicate

    $this->postJson("/api/companies/{$company->id}/workflow-definitions", $payload)
        ->assertStatus(422);
});

test('more than one default condition set is rejected', function () {
    $company = Company::factory()->create();
    $user = actingUser();
    $user->update(['company_id' => $company->id]);
    grantPermission($user, 'workflow.definitions.manage', $company->id);

    $payload = validDefinitionPayload();
    $payload['condition_sets'][] = [
        'name' => 'Second',
        'is_default' => true,
        'steps' => [
            ['step_order' => 1, 'name' => 'HR', 'approver_strategy_type' => 'hr', 'is_final_approval' => true],
        ],
    ];

    $this->postJson("/api/companies/{$company->id}/workflow-definitions", $payload)
        ->assertStatus(422);
});

test('a definition missing required fields is rejected', function () {
    $company = Company::factory()->create();
    $user = actingUser();
    $user->update(['company_id' => $company->id]);
    grantPermission($user, 'workflow.definitions.manage', $company->id);

    $this->postJson("/api/companies/{$company->id}/workflow-definitions", ['name' => 'Incomplete'])
        ->assertStatus(422);
});

test('company A cannot view or manage company B workflow definitions', function () {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();

    $user = actingUser();
    $user->update(['company_id' => $companyA->id]);
    grantPermission($user, 'workflow.definitions.manage', $companyA->id);

    $definitionB = createWorkflowDefinitionWithSteps($companyB, [
        ['name' => 'Step 1', 'is_final_approval' => true],
    ]);

    // Route-level tenant isolation: 404 before policy even runs.
    $this->getJson("/api/companies/{$companyA->id}/workflow-definitions/{$definitionB->id}")->assertStatus(404);
    // Direct attempt via the correct (company B) route: pure authorization failure.
    $this->getJson("/api/companies/{$companyB->id}/workflow-definitions/{$definitionB->id}")->assertStatus(403);
});
