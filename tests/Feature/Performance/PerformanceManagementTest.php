<?php

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use App\Domain\Workflow\Models\WorkflowInstance;
use App\Domain\Performance\Models\PerformanceEvaluation;
use App\Domain\Performance\Models\PerformanceEvaluationEvent;
use App\Domain\Workflow\Models\WorkflowDefinition;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/../Lifecycle/LifecycleTestHelpers.php';
require_once __DIR__.'/../Reporting/ReportingTestHelpers.php';

uses(RefreshDatabase::class);

/** Shared Workflow owns reviewer steps; criterion scores and the evaluation timeline remain domain data. */
function perfTemplatePayload(array $overrides = []): array
{
    return $overrides + [
        'name' => 'Annual review',
        'self_assessment_enabled' => true,
        'criteria' => [
            ['name' => 'Quality', 'description' => 'Work quality', 'weight' => 40, 'evaluation_method' => 'rating'],
            ['name' => 'Teamwork', 'weight' => 60, 'evaluation_method' => 'rating'],
        ],
    ];
}

function perfCreateTemplate(Company $company, array $overrides = []): array
{
    return test()->postJson(lcUrl($company, 'performance-templates'), perfTemplatePayload($overrides))
        ->assertStatus(201)->json('data');
}

function perfOpen(Company $company, array $template, $employee, string $period = '2026'): array
{
    $actor = auth('sanctum')->user();
    if (! WorkflowDefinition::query()->where('company_id', $company->id)->where('operation_type', 'performance_evaluation')->where('status', 'active')->exists()) {
        perfConfigureWorkflow($company, $actor, [
            ['name' => 'Performance review', 'approver_strategy_type' => 'user'],
        ]);
    }

    return test()->postJson(lcUrl($company, 'performance-evaluations'), [
        'template_id' => $template['id'], 'employee_id' => $employee->id, 'period_label' => $period,
    ])->assertStatus(201)->json('data');
}

/** Test-only company configuration; production has no implicit reviewer or scoring rule. */
function perfConfigureWorkflow(Company $company, $approver, array $steps): WorkflowDefinition
{
    $definition = createWorkflowDefinitionWithSteps($company, $steps);
    $definition->update(['operation_type' => 'performance_evaluation']);

    foreach ($definition->conditionSets->first()->steps as $step) {
        if (in_array($step->approver_strategy_type, ['user', 'hr'], true)) {
            $step->update(['approver_strategy_config' => ['user_id' => $approver->id]]);
        }
    }

    grantPermission($approver, 'workflow.instances.act', $company->id);

    return $definition->fresh('conditionSets.steps');
}

function perfScores(array $template, int|float $score = 3): array
{
    return ['scores' => array_map(fn ($c) => ['criterion_id' => $c['id'], 'score' => $score], $template['criteria'])];
}

test('a template stores criteria with name, description, weight and evaluation method', function () {
    $company = Company::factory()->create();
    lcUser($company, ['performance.manage']);

    $template = perfCreateTemplate($company);

    expect($template['criteria'])->toHaveCount(2)
        ->and($template['criteria'][0]['name'])->toBe('Quality')
        ->and($template['criteria'][0]['evaluation_method'])->toBe('rating');
});

test('company-scoped performance permissions can read and update templates without employee scope', function () {
    $company = Company::factory()->create();
    lcUser($company, ['performance.manage']);
    $template = perfCreateTemplate($company);

    $this->getJson(lcUrl($company, "performance-templates/{$template['id']}"))
        ->assertOk()
        ->assertJsonPath('data.id', $template['id']);
    $this->patchJson(lcUrl($company, "performance-templates/{$template['id']}"), ['name' => 'Updated review'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Updated review');
});

test('a template without criteria is refused', function () {
    $company = Company::factory()->create();
    lcUser($company, ['performance.manage']);

    $this->postJson(lcUrl($company, 'performance-templates'), ['name' => 'Empty'])->assertStatus(422);
});

test('opening an evaluation fails closed until the company configures a performance workflow', function () {
    $company = Company::factory()->create();
    $subject = lcEmployee($company);
    lcUser($company, ['performance.manage']);
    $template = perfCreateTemplate($company);

    $this->postJson(lcUrl($company, 'performance-evaluations'), [
        'template_id' => $template['id'], 'employee_id' => $subject->id, 'period_label' => '2026',
    ])->assertStatus(409)->assertJsonPath('error', 'workflow_required');

    expect(PerformanceEvaluation::forCompany($company->id)->count())->toBe(0);
});

test('the full documented workflow runs from open to closure with a complete timeline', function () {
    $company = Company::factory()->create();
    $subject = lcEmployee($company);
    $manage = lcUser($company, ['performance.manage', 'performance.view']);
    $template = perfCreateTemplate($company);
    $evaluation = perfOpen($company, $template, $subject);
    $url = fn (string $step) => lcUrl($company, "performance-evaluations/{$evaluation['id']}/{$step}");

    expect($evaluation['status'])->toBe('awaiting_self_assessment');

    lcUser($company, [], $subject);
    $selfAssessment = $this->postJson($url('self'), perfScores($template, 4))
        ->assertStatus(200)->assertJsonPath('data.status', 'awaiting_workflow')->json('data');

    $this->actingAs($manage, 'sanctum');
    $workflowUrl = lcUrl($company, "workflow-instances/{$selfAssessment['workflow_instance_id']}");
    $this->postJson("{$workflowUrl}/approve", ['expected_step_order' => 1] + perfScores($template, 3))
        ->assertStatus(200)->assertJsonPath('data.status', 'approved');
    expect(PerformanceEvaluation::forCompany($company->id)->findOrFail($evaluation['id'])->fresh()->status->value)
        ->toBe('approved');

    lcUser($company, ['performance.manage']);
    $this->postJson($url('close'))->assertStatus(200)->assertJsonPath('data.status', 'closed');

    $final = PerformanceEvaluation::forCompany($company->id)->findOrFail($evaluation['id']);
    expect($final->closed_at)->not->toBeNull()
        ->and(PerformanceEvaluationEvent::where('evaluation_id', $final->id)->count())->toBe(4)
        ->and($final->scores()->count())->toBe(4);
});

test('without self-assessment the evaluation starts in shared workflow and the self step is refused', function () {
    $company = Company::factory()->create();
    $subject = lcEmployee($company);
    lcUser($company, ['performance.manage']);
    $template = perfCreateTemplate($company, ['self_assessment_enabled' => false]);
    $evaluation = perfOpen($company, $template, $subject);

    expect($evaluation['status'])->toBe('awaiting_workflow')
        ->and($evaluation['workflow_instance_id'])->not->toBeNull();

    lcUser($company, [], $subject);
    $this->postJson(lcUrl($company, "performance-evaluations/{$evaluation['id']}/self"), perfScores($template))
        ->assertStatus(409)->assertJsonPath('error', 'performance_wrong_stage');
});

test('steps cannot be skipped or repeated', function () {
    $company = Company::factory()->create();
    $subject = lcEmployee($company);
    $approver = lcUser($company, ['performance.manage', 'performance.approve']);
    perfConfigureWorkflow($company, $approver, [
        ['name' => 'First review', 'approver_strategy_type' => 'user'],
        ['name' => 'Final review', 'approver_strategy_type' => 'user', 'is_final_approval' => true],
    ]);
    $template = perfCreateTemplate($company, ['self_assessment_enabled' => false]);
    $evaluation = perfOpen($company, $template, $subject);
    $url = lcUrl($company, "workflow-instances/{$evaluation['workflow_instance_id']}");

    $this->postJson("{$url}/approve", ['expected_step_order' => 2])->assertStatus(422);

    $this->postJson("{$url}/approve", ['expected_step_order' => 1])->assertStatus(200);
    $this->postJson("{$url}/approve", ['expected_step_order' => 1])->assertStatus(422);
    $this->postJson("{$url}/approve", ['expected_step_order' => 2])->assertStatus(200);
});

test('the subject employee cannot review, approve or close their own evaluation', function () {
    $company = Company::factory()->create();
    $subject = lcEmployee($company);
    lcUser($company, ['performance.manage']);
    $template = perfCreateTemplate($company, ['self_assessment_enabled' => false]);
    $evaluation = perfOpen($company, $template, $subject);
    $workflowUrl = lcUrl($company, "workflow-instances/{$evaluation['workflow_instance_id']}");

    lcUser($company, ['workflow.instances.act', 'performance.manage', 'performance.approve'], $subject);
    $this->postJson("{$workflowUrl}/approve", ['expected_step_order' => 1])->assertStatus(403);
    $this->postJson(lcUrl($company, "performance-evaluations/{$evaluation['id']}/close"))->assertStatus(403);
});

test('only the subject employee can submit the self-assessment', function () {
    $company = Company::factory()->create();
    $subject = lcEmployee($company);
    lcUser($company, ['performance.manage']);
    $template = perfCreateTemplate($company);
    $evaluation = perfOpen($company, $template, $subject);

    lcUser($company, ['performance.manage', 'performance.review_manager', 'performance.approve']);
    $this->postJson(lcUrl($company, "performance-evaluations/{$evaluation['id']}/self"), perfScores($template))->assertStatus(403);
});

test('a user without the step permission is refused and an unauthenticated request is rejected', function () {
    $company = Company::factory()->create();
    $subject = lcEmployee($company);
    lcUser($company, ['performance.manage']);
    $template = perfCreateTemplate($company, ['self_assessment_enabled' => false]);
    $evaluation = perfOpen($company, $template, $subject);

    lcUser($company, ['performance.view']);
    $this->postJson(lcUrl($company, "workflow-instances/{$evaluation['workflow_instance_id']}/approve"), ['expected_step_order' => 1])
        ->assertStatus(403);
});

test('unauthenticated requests are rejected', function () {
    $company = Company::factory()->create();

    $this->getJson(lcUrl($company, 'performance-evaluations'))->assertStatus(401);
    $this->getJson(lcUrl($company, 'performance-templates'))->assertStatus(401);
    $this->postJson(lcUrl($company, 'performance-evaluations/1/manager'))->assertStatus(401);
});

test('another company cannot read or act on an evaluation (tenant isolation)', function () {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();
    $subject = lcEmployee($companyA);
    lcUser($companyA, ['performance.manage']);
    $template = perfCreateTemplate($companyA, ['self_assessment_enabled' => false]);
    $evaluation = perfOpen($companyA, $template, $subject);

    lcUser($companyB, ['performance.view', 'performance.manage', 'performance.review_manager', 'performance.approve']);

    // A member of company B addressing company A's route must be refused (403 or 404), never served.
    expect($this->getJson(lcUrl($companyA, "performance-evaluations/{$evaluation['id']}"))->status())->toBeIn([403, 404]);
    expect($this->postJson(lcUrl($companyA, "workflow-instances/{$evaluation['workflow_instance_id']}/approve"), ['expected_step_order' => 1])->status())->toBeIn([403, 404]);
    expect(PerformanceEvaluation::forCompany($companyA->id)->find($evaluation['id'])->status->value)->toBe('awaiting_workflow');
    $this->getJson(lcUrl($companyB, "performance-evaluations/{$evaluation['id']}"))->assertStatus(404);
    $this->postJson(lcUrl($companyB, 'performance-evaluations'), [
        'template_id' => $template['id'], 'employee_id' => $subject->id, 'period_label' => '2026',
    ])->assertStatus(404);
});

test('scores must reference criteria of the evaluation template', function () {
    $company = Company::factory()->create();
    $subject = lcEmployee($company);
    lcUser($company, ['performance.manage']);
    $template = perfCreateTemplate($company, ['self_assessment_enabled' => false]);
    $other = perfCreateTemplate($company, ['name' => 'Other']);
    $evaluation = perfOpen($company, $template, $subject);
    $url = lcUrl($company, "workflow-instances/{$evaluation['workflow_instance_id']}/approve");

    $this->postJson($url, ['expected_step_order' => 1] + perfScores($other))->assertStatus(422)->assertJsonPath('error', 'performance_unknown_criterion');

    $dup = ['scores' => [['criterion_id' => $template['criteria'][0]['id'], 'score' => 1], ['criterion_id' => $template['criteria'][0]['id'], 'score' => 2]]];
    $this->postJson($url, ['expected_step_order' => 1] + $dup)->assertStatus(422)->assertJsonPath('error', 'performance_duplicate_criterion');

    $this->postJson($url, ['expected_step_order' => 1, 'scores' => [['criterion_id' => $template['criteria'][0]['id'], 'score' => -1]]])->assertStatus(422);
    expect(PerformanceEvaluation::forCompany($company->id)->find($evaluation['id'])->status->value)->toBe('awaiting_workflow');
});

test('criteria cannot be changed once evaluations exist, but the template can be deactivated', function () {
    $company = Company::factory()->create();
    $subject = lcEmployee($company);
    lcUser($company, ['performance.manage']);
    $template = perfCreateTemplate($company);
    perfOpen($company, $template, $subject);

    $this->patchJson(lcUrl($company, "performance-templates/{$template['id']}"), ['criteria' => [['name' => 'X', 'weight' => 1, 'evaluation_method' => 'm']]])
        ->assertStatus(409)->assertJsonPath('error', 'performance_template_in_use');
    $this->patchJson(lcUrl($company, "performance-templates/{$template['id']}"), ['is_active' => false])->assertStatus(200);
    $this->postJson(lcUrl($company, 'performance-evaluations'), ['template_id' => $template['id'], 'employee_id' => lcEmployee($company)->id, 'period_label' => '2027'])
        ->assertStatus(409)->assertJsonPath('error', 'performance_template_inactive');
});

test('opening refuses inactive employees and duplicate unfinished evaluations', function () {
    $company = Company::factory()->create();
    $subject = lcEmployee($company);
    $inactive = lcEmployee($company, ['status' => 'inactive']);
    lcUser($company, ['performance.manage']);
    $template = perfCreateTemplate($company);

    perfOpen($company, $template, $subject);
    $this->postJson(lcUrl($company, 'performance-evaluations'), ['template_id' => $template['id'], 'employee_id' => $subject->id, 'period_label' => '2026'])
        ->assertStatus(409)->assertJsonPath('error', 'performance_duplicate_evaluation');
    $this->postJson(lcUrl($company, 'performance-evaluations'), ['template_id' => $template['id'], 'employee_id' => $inactive->id, 'period_label' => '2026'])
        ->assertStatus(409)->assertJsonPath('error', 'performance_employee_not_active');
});

test('an employee without the view permission only sees their own evaluations', function () {
    $company = Company::factory()->create();
    $mine = lcEmployee($company);
    $theirs = lcEmployee($company);
    lcUser($company, ['performance.manage']);
    $template = perfCreateTemplate($company);
    $own = perfOpen($company, $template, $mine);
    $other = perfOpen($company, $template, $theirs);

    lcUser($company, [], $mine);
    $this->getJson(lcUrl($company, 'performance-evaluations'))->assertStatus(200)
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own['id']);
    $this->getJson(lcUrl($company, "performance-evaluations/{$other['id']}"))->assertStatus(403);
});

test('a scoped performance.view returns 404 for out-of-scope details and limits the list', function () {
    $company = Company::factory()->create();
    $manager = lcEmployee($company);
    $directReport = lcEmployee($company, ['manager_id' => $manager->id]);
    $outsideScope = lcEmployee($company);

    lcUser($company, ['performance.manage']);
    $template = perfCreateTemplate($company);
    $managerEvaluation = perfOpen($company, $template, $manager);
    $reportEvaluation = perfOpen($company, $template, $directReport);
    $outsideEvaluation = perfOpen($company, $template, $outsideScope);

    rpUser($company, ['performance.view' => [['employees_under_manager', null]]], $manager);

    $response = $this->getJson(lcUrl($company, 'performance-evaluations'))->assertOk();

    expect($response->json('data'))->toHaveCount(2)
        ->and(collect($response->json('data'))->pluck('id')->sort()->values()->all())
        ->toBe(collect([$managerEvaluation['id'], $reportEvaluation['id']])->sort()->values()->all());

    $this->getJson(lcUrl($company, "performance-evaluations/{$reportEvaluation['id']}"))->assertOk();
    $this->getJson(lcUrl($company, "performance-evaluations/{$managerEvaluation['id']}"))->assertOk();
    $this->getJson(lcUrl($company, "performance-evaluations/{$outsideEvaluation['id']}"))->assertNotFound();
});

test('review managers can read only assigned evaluations and their related templates', function () {
    $company = Company::factory()->create();
    $manager = lcEmployee($company);
    $directReport = lcEmployee($company, ['manager_id' => $manager->id]);
    $otherEmployee = lcEmployee($company);
    $managerUser = rpUser($company, ['performance.review_manager' => [['employees_under_manager', null]]], $manager);
    $opener = lcUser($company, ['performance.manage']);
    perfConfigureWorkflow($company, $opener, [
        ['name' => 'Manager review', 'approver_strategy_type' => 'direct_manager'],
    ]);
    $template = perfCreateTemplate($company, ['self_assessment_enabled' => false]);
    $unrelatedTemplate = perfCreateTemplate($company, ['name' => 'Unrelated template']);
    $assignedEvaluation = perfOpen($company, $template, $directReport);
    $outsideEvaluation = perfOpen($company, $template, $otherEmployee);

    $this->actingAs($managerUser, 'sanctum');
    $response = $this->getJson(lcUrl($company, 'performance-evaluations'))->assertOk();
    expect(collect($response->json('data'))->pluck('id')->all())->toBe([$assignedEvaluation['id']]);
    $this->getJson(lcUrl($company, "performance-evaluations/{$assignedEvaluation['id']}"))->assertOk();
    $this->getJson(lcUrl($company, "performance-evaluations/{$outsideEvaluation['id']}"))->assertNotFound();
    $this->getJson(lcUrl($company, "performance-templates/{$template['id']}"))->assertOk();
    $this->getJson(lcUrl($company, "performance-templates/{$unrelatedTemplate['id']}"))->assertForbidden();
});

test('shared workflow approval preserves the assigned manager employee scope', function () {
    $company = Company::factory()->create();
    $manager = lcEmployee($company);
    $directReport = lcEmployee($company, ['manager_id' => $manager->id]);
    $otherManager = lcEmployee($company);
    $outsideScope = lcEmployee($company, ['manager_id' => $otherManager->id]);
    User::factory()->create(['company_id' => $company->id, 'employee_id' => $otherManager->id]);

    $managerUser = rpUser($company, [
        'performance.review_manager' => [['employees_under_manager', null]],
        'workflow.instances.act',
    ], $manager);

    $opener = lcUser($company, ['performance.manage']);
    perfConfigureWorkflow($company, $opener, [
        ['name' => 'Manager review', 'approver_strategy_type' => 'direct_manager'],
    ]);
    $template = perfCreateTemplate($company, ['self_assessment_enabled' => false]);
    $reportEvaluation = perfOpen($company, $template, $directReport);
    $outsideEvaluation = perfOpen($company, $template, $outsideScope);

    $this->actingAs($managerUser, 'sanctum');
    $reportWorkflow = lcUrl($company, "workflow-instances/{$reportEvaluation['workflow_instance_id']}");
    $outsideWorkflow = lcUrl($company, "workflow-instances/{$outsideEvaluation['workflow_instance_id']}");
    $this->postJson("{$reportWorkflow}/approve", ['expected_step_order' => 1] + perfScores($template))
        ->assertOk()->assertJsonPath('data.status', 'approved');
    $this->postJson("{$outsideWorkflow}/approve", ['expected_step_order' => 1] + perfScores($template))
        ->assertForbidden();
    expect(PerformanceEvaluation::forCompany($company->id)->find($outsideEvaluation['id'])->status->value)
        ->toBe('awaiting_workflow');
});

test('shared workflow final approval is denied outside the approver employee scope', function () {
    $company = Company::factory()->create();
    $subject = lcEmployee($company);
    $manager = lcEmployee($company);

    $admin = lcUser($company, ['performance.manage']);
    $approver = rpUser($company, [
        'performance.approve' => [['employees_under_manager', null]],
        'workflow.instances.act',
    ], $manager);
    perfConfigureWorkflow($company, $approver, [
        ['name' => 'Final approval', 'approver_strategy_type' => 'hr', 'is_final_approval' => true],
    ]);
    $this->actingAs($admin, 'sanctum');
    $template = perfCreateTemplate($company, ['self_assessment_enabled' => false]);
    $evaluation = perfOpen($company, $template, $subject);
    $this->actingAs($approver, 'sanctum');
    $url = lcUrl($company, "workflow-instances/{$evaluation['workflow_instance_id']}/approve");
    $this->postJson($url, ['expected_step_order' => 1])->assertForbidden();
    expect(PerformanceEvaluation::forCompany($company->id)->find($evaluation['id'])->status->value)
        ->toBe('awaiting_workflow');
});

test('return and resubmit update Performance state while preserving shared workflow history', function () {
    $company = Company::factory()->create();
    $subject = lcEmployee($company);
    $requester = lcUser($company, ['performance.manage']);
    $template = perfCreateTemplate($company, ['self_assessment_enabled' => false]);
    $evaluation = perfOpen($company, $template, $subject);
    $workflowUrl = lcUrl($company, "workflow-instances/{$evaluation['workflow_instance_id']}");

    $this->postJson("{$workflowUrl}/return", ['expected_step_order' => 1, 'reason' => 'Please clarify the review notes.'])
        ->assertOk()->assertJsonPath('data.status', 'returned');
    expect(PerformanceEvaluation::forCompany($company->id)->find($evaluation['id'])->status->value)
        ->toBe('returned');

    $this->postJson(lcUrl($company, "performance-evaluations/{$evaluation['id']}/resubmit"), ['note' => 'Clarification supplied.'])
        ->assertOk()->assertJsonPath('data.status', 'awaiting_workflow');

    $instance = WorkflowInstance::query()->findOrFail($evaluation['workflow_instance_id']);
    expect($instance->actions->pluck('action.value')->all())->toBe(['submit', 'return', 'submit'])
        ->and(PerformanceEvaluation::forCompany($company->id)->find($evaluation['id'])->events()->count())->toBe(3);
});

test('a scoped performance manage permission returns 403 when opening an out-of-scope evaluation', function () {
    $company = Company::factory()->create();
    $manager = lcEmployee($company);
    $directReport = lcEmployee($company, ['manager_id' => $manager->id]);
    $outsideScope = lcEmployee($company);
    $managerUser = rpUser(
    $company,
    ['performance.manage' => [['employees_under_manager', null]]],
    $manager
);

$this->actingAs($managerUser, 'sanctum');

$template = perfCreateTemplate($company);

perfOpen($company, $template, $directReport);
    $this->postJson(lcUrl($company, 'performance-evaluations'), [
        'template_id' => $template['id'], 'employee_id' => $outsideScope->id, 'period_label' => '2026',
    ])->assertForbidden();

    expect(PerformanceEvaluation::forCompany($company->id)->where('employee_id', $outsideScope->id)->exists())
        ->toBeFalse();
});

test('performance read permissions intersect scopes and follow current direct reports', function () {
    $company = Company::factory()->create();
    $otherCompany = Company::factory()->create();
    $manager = lcEmployee($company);
    $newManager = lcEmployee($company);
    $directReport = lcEmployee($company, ['manager_id' => $manager->id]);
    $indirectReport = lcEmployee($company, ['manager_id' => $directReport->id]);
    $transferredReport = lcEmployee($company, ['manager_id' => $manager->id]);
    $otherCompanyEmployee = lcEmployee($otherCompany);

    rpUser($company, ['performance.manage']);
    $template = perfCreateTemplate($company);
    $evaluations = [];
    foreach ([$directReport, $indirectReport, $transferredReport] as $employee) {
        $evaluations[$employee->id] = perfOpen($company, $template, $employee);
    }
    $transferredReport->update(['manager_id' => $newManager->id]);

    $otherCompanyOwner = rpUser($otherCompany, ['performance.manage']);
    $this->actingAs($otherCompanyOwner, 'sanctum');
    $otherTemplate = perfCreateTemplate($otherCompany);
    perfOpen($otherCompany, $otherTemplate, $otherCompanyEmployee);

    $viewNarrowManageWide = rpUser($company, [
        'performance.view' => [['employees_under_manager', null]],
        'performance.manage' => [['company', null]],
    ], $manager);
    $viewWideManageNarrow = rpUser($company, [
        'performance.view' => [['company', null]],
        'performance.manage' => [['employees_under_manager', null]],
    ], $manager);
    $bothNarrow = rpUser($company, [
        'performance.view' => [['employees_under_manager', null]],
        'performance.manage' => [['employees_under_manager', null]],
    ], $manager);

    foreach ([$viewNarrowManageWide, $viewWideManageNarrow, $bothNarrow] as $reader) {
        $this->actingAs($reader, 'sanctum');
        $response = $this->getJson(lcUrl($company, 'performance-evaluations'))->assertOk();

        expect(collect($response->json('data'))->pluck('employee_id')->all())
            ->toBe([$directReport->id]);
        $this->getJson(lcUrl($company, "performance-evaluations/{$evaluations[$directReport->id]['id']}"))
            ->assertOk();
        $this->getJson(lcUrl($company, "performance-evaluations/{$evaluations[$indirectReport->id]['id']}"))
            ->assertNotFound();
    }

    $newManagerReader = rpUser($company, [
        'performance.view' => [['employees_under_manager', null]],
    ], $newManager);
    $this->actingAs($newManagerReader, 'sanctum');
    $this->getJson(lcUrl($company, 'performance-evaluations'))
        ->assertOk()
        ->assertJsonPath('data.0.employee_id', $transferredReport->id);

    $oldManagerReader = rpUser($company, [
        'performance.view' => [['employees_under_manager', null]],
    ], $manager);
    $this->actingAs($oldManagerReader, 'sanctum');
    $this->getJson(lcUrl($company, "performance-evaluations/{$evaluations[$transferredReport->id]['id']}"))
        ->assertNotFound();

    $singlePermissionReader = rpUser($company, [
        'performance.view' => [['company', null]],
    ]);
    $this->actingAs($singlePermissionReader, 'sanctum');
    $response = $this->getJson(lcUrl($company, 'performance-evaluations'))->assertOk();
    expect(collect($response->json('data'))->pluck('employee_id')->all())
        ->toEqualCanonicalizing([$directReport->id, $indirectReport->id, $transferredReport->id])
        ->not->toContain($otherCompanyEmployee->id);
});

test('performance read fails closed when its only permission has a missing or invalid scope', function () {
    $company = Company::factory()->create();
    $manager = lcEmployee($company);
    $directReport = lcEmployee($company, ['manager_id' => $manager->id]);
    rpUser($company, ['performance.manage']);
    $template = perfCreateTemplate($company);
    $evaluation = perfOpen($company, $template, $directReport);

    $missingScopeReader = rpUser($company, ['performance.view' => []], $manager);
    $invalidScopeReader = rpUser($company, [
        'performance.view' => [['employees_under_manager', $directReport->id]],
    ], $manager);

    foreach ([$missingScopeReader, $invalidScopeReader] as $reader) {
        $this->actingAs($reader, 'sanctum');
        $this->getJson(lcUrl($company, 'performance-evaluations'))
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->getJson(lcUrl($company, "performance-evaluations/{$evaluation['id']}"))
            ->assertForbidden();
    }
});

test('performance direct-manager read scope is enforced when the other permission scope is invalid', function () {
    $company = Company::factory()->create();
    $manager = lcEmployee($company);
    $directReport = lcEmployee($company, ['manager_id' => $manager->id]);
    $outsideReport = lcEmployee($company);

    rpUser($company, ['performance.manage']);
    $template = perfCreateTemplate($company);
    $directEvaluation = perfOpen($company, $template, $directReport);
    $outsideEvaluation = perfOpen($company, $template, $outsideReport);

    $readScoped = rpUser($company, [
        'performance.view' => [['employees_under_manager', null]],
        'performance.manage' => [['employees_under_manager', $directReport->id]],
    ], $manager);
    $manageScoped = rpUser($company, [
        'performance.view' => [['employees_under_manager', $directReport->id]],
        'performance.manage' => [['employees_under_manager', null]],
    ], $manager);
    $singlePermission = rpUser($company, [
        'performance.view' => [['employees_under_manager', null]],
    ], $manager);

    foreach ([$readScoped, $manageScoped, $singlePermission] as $reader) {
        $this->actingAs($reader, 'sanctum');
        $response = $this->getJson(lcUrl($company, 'performance-evaluations'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.employee_id', $directReport->id);

        expect(collect($response->json('data'))->pluck('employee_id')->all())
            ->toBe([$directReport->id]);

        $this->getJson(lcUrl($company, "performance-evaluations/{$directEvaluation['id']}"))
            ->assertOk()
            ->assertJsonPath('data.employee_id', $directReport->id);
        $this->getJson(lcUrl($company, "performance-evaluations/{$outsideEvaluation['id']}"))
            ->assertNotFound();
    }
});

test('performance read with two invalid scopes denies others but preserves subject self-read', function () {
    $company = Company::factory()->create();
    $manager = lcEmployee($company);
    $directReport = lcEmployee($company, ['manager_id' => $manager->id]);

    rpUser($company, ['performance.manage']);
    $template = perfCreateTemplate($company);
    $ownEvaluation = perfOpen($company, $template, $manager);
    $otherEvaluation = perfOpen($company, $template, $directReport);
    $reader = rpUser($company, [
        'performance.view' => [['employees_under_manager', $directReport->id]],
        'performance.manage' => [['employees_under_manager', $directReport->id]],
    ], $manager);

    $this->actingAs($reader, 'sanctum');
    $response = $this->getJson(lcUrl($company, 'performance-evaluations'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.employee_id', $manager->id);
    expect(collect($response->json('data'))->pluck('employee_id')->all())
        ->toBe([$manager->id]);

    $this->getJson(lcUrl($company, "performance-evaluations/{$ownEvaluation['id']}"))
        ->assertOk()
        ->assertJsonPath('data.employee_id', $manager->id);
    $this->getJson(lcUrl($company, "performance-evaluations/{$otherEvaluation['id']}"))
        ->assertForbidden();
});

test('platform identity manage does not grant broad reads or employee performance creation', function () {
    $company = Company::factory()->create();
    $manager = lcEmployee($company);
    $directReport = lcEmployee($company, ['manager_id' => $manager->id]);

    rpUser($company, ['performance.manage']);
    $template = perfCreateTemplate($company);
    $ownEvaluation = perfOpen($company, $template, $manager);
    $otherEvaluation = perfOpen($company, $template, $directReport);
    $platformManager = User::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $manager->id,
    ]);
    grantPlatformAdmin($platformManager);

    $this->actingAs($platformManager, 'sanctum');
    $response = $this->getJson(lcUrl($company, 'performance-evaluations'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.employee_id', $manager->id);
    expect(collect($response->json('data'))->pluck('employee_id')->all())
        ->toBe([$manager->id]);

    $this->getJson(lcUrl($company, "performance-evaluations/{$ownEvaluation['id']}"))
        ->assertOk()
        ->assertJsonPath('data.employee_id', $manager->id);
    $this->getJson(lcUrl($company, "performance-evaluations/{$otherEvaluation['id']}"))
        ->assertForbidden();
    $this->postJson(lcUrl($company, 'performance-evaluations'), [
        'template_id' => $template['id'],
        'employee_id' => $directReport->id,
        'period_label' => '2026-platform-identity-only',
    ])->assertForbidden();
});

test('platform identity manage requires performance scope for workflow decisions', function () {
    $company = Company::factory()->create();
    $manager = lcEmployee($company);
    $subjects = [
        lcEmployee($company, ['manager_id' => $manager->id]),
        lcEmployee($company, ['manager_id' => $manager->id]),
        lcEmployee($company, ['manager_id' => $manager->id]),
    ];

    $opener = lcUser($company, ['performance.manage']);
    perfConfigureWorkflow($company, $opener, [
        ['name' => 'Manager review', 'approver_strategy_type' => 'direct_manager'],
    ]);
    $template = perfCreateTemplate($company, ['self_assessment_enabled' => false]);
    $evaluations = array_map(fn ($subject) => perfOpen($company, $template, $subject), $subjects);

    $platformManager = User::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $manager->id,
    ]);
    grantPlatformAdmin($platformManager);
    grantPermission($platformManager, 'workflow.instances.act', $company->id);
    $this->actingAs($platformManager, 'sanctum');

    $workflowUrl = fn (array $evaluation) => lcUrl($company, "workflow-instances/{$evaluation['workflow_instance_id']}");

    $this->postJson($workflowUrl($evaluations[0]).'/approve', ['expected_step_order' => 1])
        ->assertForbidden();
    expect(PerformanceEvaluation::forCompany($company->id)->findOrFail($evaluations[0]['id'])->status->value)
        ->toBe('awaiting_workflow');

    $scopedPlatformManager = rpUser($company, [
        'performance.review_manager' => [['employees_under_manager', null]],
        'workflow.instances.act',
    ], $manager);
    grantPlatformAdmin($scopedPlatformManager);
    $this->actingAs($scopedPlatformManager, 'sanctum');

    $this->postJson($workflowUrl($evaluations[0]).'/approve', ['expected_step_order' => 1])
        ->assertOk()->assertJsonPath('data.status', 'approved');
    $this->postJson($workflowUrl($evaluations[1]).'/reject', ['expected_step_order' => 1, 'reason' => 'Not approved.'])
        ->assertOk()->assertJsonPath('data.status', 'rejected');
    $this->postJson($workflowUrl($evaluations[2]).'/return', ['expected_step_order' => 1, 'reason' => 'Please revise.'])
        ->assertOk()->assertJsonPath('data.status', 'returned');
});

test('company-scoped HR performance permission authorizes an assigned HR review', function () {
    $company = Company::factory()->create();
    $subject = lcEmployee($company);
    $owner = rpUser($company, ['performance.manage' => [['company', null]]]);
    $hrReviewer = rpUser($company, [
        'performance.review_hr' => [['company', null]],
        'workflow.instances.act' => [['company', null]],
    ]);
    perfConfigureWorkflow($company, $hrReviewer, [
        ['name' => 'HR review', 'approver_strategy_type' => 'hr'],
    ]);

    $this->actingAs($owner, 'sanctum');
    $template = perfCreateTemplate($company, ['self_assessment_enabled' => false]);
    $evaluation = perfOpen($company, $template, $subject);

    $this->actingAs($hrReviewer, 'sanctum')
        ->postJson(lcUrl($company, "workflow-instances/{$evaluation['workflow_instance_id']}/approve"), [
            'expected_step_order' => 1,
        ])->assertOk()->assertJsonPath('data.status', 'approved');
});

test('platform identity manage without workflow act cannot decide a performance workflow', function () {
    $company = Company::factory()->create();
    $manager = lcEmployee($company);
    $subject = lcEmployee($company, ['manager_id' => $manager->id]);
    $opener = lcUser($company, ['performance.manage']);
    perfConfigureWorkflow($company, $opener, [
        ['name' => 'Manager review', 'approver_strategy_type' => 'direct_manager'],
    ]);
    $template = perfCreateTemplate($company, ['self_assessment_enabled' => false]);
    $evaluation = perfOpen($company, $template, $subject);

    $platformManager = User::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $manager->id,
    ]);
    grantPlatformAdmin($platformManager);
    $this->actingAs($platformManager, 'sanctum');

    $workflowUrl = lcUrl($company, "workflow-instances/{$evaluation['workflow_instance_id']}");
    $this->postJson("{$workflowUrl}/approve", ['expected_step_order' => 1])
        ->assertForbidden();
    expect(PerformanceEvaluation::forCompany($company->id)->findOrFail($evaluation['id'])->status->value)
        ->toBe('awaiting_workflow');
});

test('a former direct manager who opened an evaluation cannot cancel it after the employee transfers', function () {
    $company = Company::factory()->create();
    $formerManager = lcEmployee($company);
    $newManager = lcEmployee($company);
    $subject = lcEmployee($company, ['manager_id' => $formerManager->id]);
    $templateOwner = rpUser($company, [
        'performance.manage' => [['company', null]],
    ]);
    $template = perfCreateTemplate($company, ['self_assessment_enabled' => false]);

    $formerManagerUser = rpUser($company, [
        'performance.manage' => [['employees_under_manager', null], ['company', null]],
        'workflow.instances.cancel' => [['company', null]],
    ], $formerManager);
    perfConfigureWorkflow($company, $formerManagerUser, [
        ['name' => 'Manager review', 'approver_strategy_type' => 'direct_manager'],
    ]);

    $this->actingAs($formerManagerUser, 'sanctum');
    $evaluation = perfOpen($company, $template, $subject);
    $subject->update(['manager_id' => $newManager->id]);

    $this->postJson(lcUrl($company, "workflow-instances/{$evaluation['workflow_instance_id']}/cancel"), [
        'reason' => 'Cancel after manager transfer',
    ])->assertForbidden();

    expect(PerformanceEvaluation::forCompany($company->id)->findOrFail($evaluation['id'])->status->value)
        ->toBe('awaiting_workflow');
});

test('a former manager who opened an evaluation cannot resubmit it after the employee transfers', function () {
    $company = Company::factory()->create();
    $formerManager = lcEmployee($company);
    $newManager = lcEmployee($company);
    $subject = lcEmployee($company, ['manager_id' => $formerManager->id]);
    $templateOwner = rpUser($company, [
        'performance.manage' => [['company', null]],
    ]);
    $template = perfCreateTemplate($company, ['self_assessment_enabled' => false]);

    $formerManagerUser = rpUser($company, [
        'performance.manage' => [['employees_under_manager', null], ['company', null]],
        'workflow.instances.cancel' => [['company', null]],
        'performance.review_manager' => [['employees_under_manager', null]],
    ], $formerManager);
    perfConfigureWorkflow($company, $formerManagerUser, [
        ['name' => 'Manager review', 'approver_strategy_type' => 'direct_manager'],
    ]);

    $this->actingAs($formerManagerUser, 'sanctum');
    $evaluation = perfOpen($company, $template, $subject);
    $workflowUrl = lcUrl($company, "workflow-instances/{$evaluation['workflow_instance_id']}");
    $this->postJson("{$workflowUrl}/return", [
        'expected_step_order' => 1,
        'reason' => 'Please revise the evaluation.',
    ])->assertOk()->assertJsonPath('data.status', 'returned');

    $subject->update(['manager_id' => $newManager->id]);
    $this->postJson(lcUrl($company, "performance-evaluations/{$evaluation['id']}/resubmit"), [
        'note' => 'Resubmission by former manager',
    ])->assertForbidden();

    expect(PerformanceEvaluation::forCompany($company->id)->findOrFail($evaluation['id'])->status->value)
        ->toBe('returned');
});

test('former manager direct-report restriction intersects department scope for cancellation and resubmission', function () {
    $company = Company::factory()->create();
    $formerManager = lcEmployee($company);
    $newManager = lcEmployee($company);
    $department = \App\Domain\Organization\Models\Department::factory()->create(['company_id' => $company->id]);
    $subject = lcEmployee($company, [
        'manager_id' => $formerManager->id,
        'department_id' => $department->id,
    ]);
    $templateOwner = rpUser($company, ['performance.manage' => [['company', null]]]);
    $template = perfCreateTemplate($company, ['self_assessment_enabled' => false]);

    $formerManagerUser = rpUser($company, [
        'performance.manage' => [['department', $department->id]],
        'workflow.instances.cancel' => [['employees_under_manager', null]],
        'performance.review_manager' => [['employees_under_manager', null]],
    ], $formerManager);
    perfConfigureWorkflow($company, $formerManagerUser, [
        ['name' => 'Manager review', 'approver_strategy_type' => 'direct_manager'],
    ]);

    $this->actingAs($formerManagerUser, 'sanctum');
    $toCancel = perfOpen($company, $template, $subject, '2026-department-cancel');
    $toResubmit = perfOpen($company, $template, $subject, '2026-department-resubmit');
    $workflowUrl = lcUrl($company, "workflow-instances/{$toResubmit['workflow_instance_id']}");
    $this->postJson("{$workflowUrl}/return", [
        'expected_step_order' => 1,
        'reason' => 'Please revise the evaluation.',
    ])->assertOk();

    $subject->update(['manager_id' => $newManager->id]);
    $this->postJson(lcUrl($company, "workflow-instances/{$toCancel['workflow_instance_id']}/cancel"), [
        'reason' => 'Former manager cancellation',
    ])->assertForbidden();
    $this->postJson(lcUrl($company, "performance-evaluations/{$toResubmit['id']}/resubmit"), [
        'note' => 'Former manager resubmission',
    ])->assertForbidden();
});

test('a current direct manager with performance manage scope may cancel but a manager without it may not', function () {
    $company = Company::factory()->create();
    $formerManager = lcEmployee($company);
    $currentManager = lcEmployee($company);
    $subject = lcEmployee($company, ['manager_id' => $formerManager->id]);
    $templateOwner = rpUser($company, [
        'performance.manage' => [['company', null]],
    ]);
    $template = perfCreateTemplate($company, ['self_assessment_enabled' => false]);

    $creator = rpUser($company, [
        'performance.manage' => [['employees_under_manager', null]],
    ], $formerManager);
    perfConfigureWorkflow($company, $creator, [
        ['name' => 'Manager review', 'approver_strategy_type' => 'direct_manager'],
    ]);

    $this->actingAs($creator, 'sanctum');
    $evaluation = perfOpen($company, $template, $subject);
    $subject->update(['manager_id' => $currentManager->id]);

    $unprivilegedCurrentManager = lcUser($company, [], $currentManager);
    $this->actingAs($unprivilegedCurrentManager, 'sanctum')
        ->postJson(lcUrl($company, "workflow-instances/{$evaluation['workflow_instance_id']}/cancel"), [
            'reason' => 'Cancel without operation permission',
        ])->assertForbidden();

    $currentManagerUser = rpUser($company, [
        'performance.manage' => [['employees_under_manager', null]],
    ], $currentManager);
    $this->actingAs($currentManagerUser, 'sanctum')
        ->postJson(lcUrl($company, "workflow-instances/{$evaluation['workflow_instance_id']}/cancel"), [
            'reason' => 'Cancel as current direct manager',
        ])->assertOk()->assertJsonPath('data.status', 'cancelled');
});

test('a current direct manager may resubmit a returned evaluation only while its workflow state allows it', function () {
    $company = Company::factory()->create();
    $formerManager = lcEmployee($company);
    $currentManager = lcEmployee($company);
    $subject = lcEmployee($company, ['manager_id' => $formerManager->id]);
    $templateOwner = rpUser($company, [
        'performance.manage' => [['company', null]],
    ]);
    $template = perfCreateTemplate($company, ['self_assessment_enabled' => false]);

    $formerManagerUser = rpUser($company, [
        'performance.manage' => [['employees_under_manager', null]],
        'performance.review_manager' => [['employees_under_manager', null]],
    ], $formerManager);
    perfConfigureWorkflow($company, $formerManagerUser, [
        ['name' => 'Manager review', 'approver_strategy_type' => 'direct_manager'],
    ]);

    $this->actingAs($formerManagerUser, 'sanctum');
    $evaluation = perfOpen($company, $template, $subject);
    $workflowUrl = lcUrl($company, "workflow-instances/{$evaluation['workflow_instance_id']}");
    $this->postJson("{$workflowUrl}/return", [
        'expected_step_order' => 1,
        'reason' => 'Please revise the evaluation.',
    ])->assertOk();
    $subject->update(['manager_id' => $currentManager->id]);

    $currentManagerUser = rpUser($company, [
        'performance.manage' => [['employees_under_manager', null]],
    ], $currentManager);
    $resubmitUrl = lcUrl($company, "performance-evaluations/{$evaluation['id']}/resubmit");
    $this->actingAs($currentManagerUser, 'sanctum')
        ->postJson($resubmitUrl, ['note' => 'Updated by current direct manager'])
        ->assertOk()->assertJsonPath('data.status', 'awaiting_workflow');

    $this->postJson($resubmitUrl, ['note' => 'Already resubmitted'])
        ->assertStatus(422);
});

test('an indirect manager cannot cancel or resubmit a performance workflow', function () {
    $company = Company::factory()->create();
    $topManager = lcEmployee($company);
    $directManager = lcEmployee($company, ['manager_id' => $topManager->id]);
    $subject = lcEmployee($company, ['manager_id' => $directManager->id]);
    $templateOwner = rpUser($company, [
        'performance.manage' => [['company', null]],
    ]);
    $template = perfCreateTemplate($company, ['self_assessment_enabled' => false]);

    $directManagerUser = rpUser($company, [
        'performance.manage' => [['employees_under_manager', null]],
        'performance.review_manager' => [['employees_under_manager', null]],
    ], $directManager);
    perfConfigureWorkflow($company, $directManagerUser, [
        ['name' => 'Manager review', 'approver_strategy_type' => 'direct_manager'],
    ]);

    $this->actingAs($directManagerUser, 'sanctum');
    $evaluation = perfOpen($company, $template, $subject);
    $workflowUrl = lcUrl($company, "workflow-instances/{$evaluation['workflow_instance_id']}");
    $this->postJson("{$workflowUrl}/return", [
        'expected_step_order' => 1,
        'reason' => 'Please revise the evaluation.',
    ])->assertOk();

    $indirectManagerUser = rpUser($company, [
        'performance.manage' => [['employees_under_manager', null]],
    ], $topManager);
    $this->actingAs($indirectManagerUser, 'sanctum')
        ->postJson("{$workflowUrl}/cancel", ['reason' => 'Indirect manager cancel'])
        ->assertForbidden();
    $this->postJson(lcUrl($company, "performance-evaluations/{$evaluation['id']}/resubmit"), [
        'note' => 'Indirect manager resubmit',
    ])->assertForbidden();
});

test('a user with explicit workflow cancellation and performance scope retains HR workflow access', function () {
    $company = Company::factory()->create();
    $employee = lcEmployee($company);
    $templateOwner = rpUser($company, [
        'performance.manage' => [['company', null]],
    ]);
    $template = perfCreateTemplate($company, ['self_assessment_enabled' => false]);
    $reviewer = rpUser($company, [
        'performance.manage' => [['company', null]],
    ]);
    perfConfigureWorkflow($company, $reviewer, [
        ['name' => 'Review', 'approver_strategy_type' => 'user'],
    ]);

    $this->actingAs($templateOwner, 'sanctum');
    $toCancel = perfOpen($company, $template, $employee, '2026-cancel');
    $toResubmit = perfOpen($company, $template, $employee, '2026-resubmit');
    $workflowUrl = lcUrl($company, "workflow-instances/{$toResubmit['workflow_instance_id']}");
    $this->actingAs($reviewer, 'sanctum')
        ->postJson("{$workflowUrl}/return", [
            'expected_step_order' => 1,
            'reason' => 'Please revise the evaluation.',
        ])->assertOk();

    $hrAuthority = rpUser($company, [
        'performance.manage' => [['company', null]],
        'workflow.instances.cancel' => [['company', null]],
    ]);
    $this->actingAs($hrAuthority, 'sanctum')
        ->postJson(lcUrl($company, "workflow-instances/{$toCancel['workflow_instance_id']}/cancel"), [
            'reason' => 'Administrative cancellation',
        ])->assertOk()->assertJsonPath('data.status', 'cancelled');
    $this->postJson(lcUrl($company, "performance-evaluations/{$toResubmit['id']}/resubmit"), [
        'note' => 'Administrative resubmission',
    ])->assertOk()->assertJsonPath('data.status', 'awaiting_workflow');
});

test('cancel behavior for workflow instances unrelated to performance evaluations is unchanged', function () {
    $company = Company::factory()->create();
    $creator = lcUser($company, []);
    $definition = createWorkflowDefinitionWithSteps($company, [
        ['name' => 'HR review', 'approver_strategy_type' => 'hr', 'is_final_approval' => true],
    ]);
    $instance = app(\App\Application\Actions\Workflow\StartWorkflowInstanceAction::class)
        ->execute($definition, $company, $creator);

    $this->actingAs($creator, 'sanctum')
        ->postJson(lcUrl($company, "workflow-instances/{$instance->id}/cancel"), [
            'reason' => 'Cancel non-performance workflow',
        ])->assertOk()->assertJsonPath('data.status', 'cancelled');
});

test('employee self-service applies only to the authenticated employee own performance evaluations', function () {
    $company = Company::factory()->create();
    $subject = lcEmployee($company);
    $otherEmployee = lcEmployee($company);
    $owner = rpUser($company, ['performance.manage' => [['company', null]]]);
    $template = perfCreateTemplate($company, ['self_assessment_enabled' => false]);
    $reviewer = rpUser($company, ['performance.manage' => [['company', null]]]);
    perfConfigureWorkflow($company, $reviewer, [
        ['name' => 'Review', 'approver_strategy_type' => 'user'],
    ]);

    $this->actingAs($owner, 'sanctum');
    $ownCancel = perfOpen($company, $template, $subject, '2026-self-cancel');
    $ownResubmit = perfOpen($company, $template, $subject, '2026-self-resubmit');
    $otherResubmit = perfOpen($company, $template, $otherEmployee, '2026-other-resubmit');

    $this->actingAs($reviewer, 'sanctum');
    foreach ([$ownResubmit, $otherResubmit] as $evaluation) {
        $this->postJson(lcUrl($company, "workflow-instances/{$evaluation['workflow_instance_id']}/return"), [
            'expected_step_order' => 1,
            'reason' => 'Please revise the evaluation.',
        ])->assertOk();
    }

    $subjectUser = lcUser($company, [], $subject);
    $this->actingAs($subjectUser, 'sanctum')
        ->postJson(lcUrl($company, "performance-evaluations/{$ownResubmit['id']}/resubmit"), [
            'note' => 'Employee self-service resubmission',
        ])->assertOk();

    $this->postJson(lcUrl($company, "performance-evaluations/{$otherResubmit['id']}/resubmit"), [
        'note' => 'Attempt against another employee evaluation',
    ])->assertForbidden();

    $this->postJson(lcUrl($company, "workflow-instances/{$ownCancel['workflow_instance_id']}/cancel"), [
        'reason' => 'Employee self-service cancellation',
    ])->assertOk()->assertJsonPath('data.status', 'cancelled');

    $this->postJson(lcUrl($company, "workflow-instances/{$otherResubmit['workflow_instance_id']}/cancel"), [
        'reason' => 'Attempt to cancel another employee evaluation',
    ])->assertForbidden();
});

test('performance cancellation accepts either valid permission without intersecting unrelated scopes', function () {
    $company = Company::factory()->create();
    $department = \App\Domain\Organization\Models\Department::factory()->create(['company_id' => $company->id]);
    $employeeOutsideDepartment = lcEmployee($company);
    $templateOwner = rpUser($company, [
        'performance.manage' => [['company', null]],
    ]);
    $template = perfCreateTemplate($company, ['self_assessment_enabled' => false]);
    $reviewer = rpUser($company, [
        'performance.manage' => [['company', null]],
    ]);
    perfConfigureWorkflow($company, $reviewer, [
        ['name' => 'Review', 'approver_strategy_type' => 'user'],
    ]);

    $this->actingAs($templateOwner, 'sanctum');
    $departmentScopedAlternative = perfOpen($company, $template, $employeeOutsideDepartment, '2026-alt-scope');
    $cancelOnly = perfOpen($company, $template, lcEmployee($company), '2026-cancel-only');
    $manageOnly = perfOpen($company, $template, lcEmployee($company), '2026-manage-only');

    $cancelAndManage = rpUser($company, [
        'workflow.instances.cancel' => [['company', null]],
        'performance.manage' => [['department', $department->id]],
    ]);
    $this->actingAs($cancelAndManage, 'sanctum')
        ->postJson(lcUrl($company, "workflow-instances/{$departmentScopedAlternative['workflow_instance_id']}/cancel"), [
            'reason' => 'Use the company-scoped cancellation grant',
        ])->assertOk()->assertJsonPath('data.status', 'cancelled');

    $cancelOnlyUser = rpUser($company, [
        'workflow.instances.cancel' => [['company', null]],
    ]);
    $this->actingAs($cancelOnlyUser, 'sanctum')
        ->postJson(lcUrl($company, "workflow-instances/{$cancelOnly['workflow_instance_id']}/cancel"), [
            'reason' => 'Use cancellation permission alone',
        ])->assertOk()->assertJsonPath('data.status', 'cancelled');

    $manageOnlyUser = rpUser($company, [
        'performance.manage' => [['company', null]],
    ]);
    $this->actingAs($manageOnlyUser, 'sanctum')
        ->postJson(lcUrl($company, "workflow-instances/{$manageOnly['workflow_instance_id']}/cancel"), [
            'reason' => 'Use performance management permission alone',
        ])->assertOk()->assertJsonPath('data.status', 'cancelled');
});

test('performance resubmission uses the performance manage scope and ignores cancellation scope', function () {
    $company = Company::factory()->create();
    $department = \App\Domain\Organization\Models\Department::factory()->create(['company_id' => $company->id]);
    $employeeOutsideDepartment = lcEmployee($company);
    $templateOwner = rpUser($company, [
        'performance.manage' => [['company', null]],
    ]);
    $template = perfCreateTemplate($company, ['self_assessment_enabled' => false]);
    $reviewer = rpUser($company, [
        'performance.manage' => [['company', null]],
    ]);
    perfConfigureWorkflow($company, $reviewer, [
        ['name' => 'Review', 'approver_strategy_type' => 'user'],
    ]);

    $this->actingAs($templateOwner, 'sanctum');
    $evaluation = perfOpen($company, $template, $employeeOutsideDepartment);
    $workflowUrl = lcUrl($company, "workflow-instances/{$evaluation['workflow_instance_id']}");
    $this->actingAs($reviewer, 'sanctum')
        ->postJson("{$workflowUrl}/return", [
            'expected_step_order' => 1,
            'reason' => 'Please revise the evaluation.',
        ])->assertOk();

    $resubmitter = rpUser($company, [
        'performance.manage' => [['company', null]],
        'workflow.instances.cancel' => [['department', $department->id]],
    ]);
    $this->actingAs($resubmitter, 'sanctum')
        ->postJson(lcUrl($company, "performance-evaluations/{$evaluation['id']}/resubmit"), [
            'note' => 'Resubmit using performance.manage company scope',
        ])->assertOk()->assertJsonPath('data.status', 'awaiting_workflow');
});

test('performance workflow actions fail closed when the only permission grant has missing or invalid scope metadata', function () {
    $company = Company::factory()->create();
    $employee = lcEmployee($company);
    $owner = rpUser($company, ['performance.manage' => [['company', null]]]);
    $template = perfCreateTemplate($company, ['self_assessment_enabled' => false]);

    $this->actingAs($owner, 'sanctum');
    $evaluation = perfOpen($company, $template, $employee);

    $missingScopeUser = rpUser($company, [
        'performance.manage' => [],
    ]);
    $invalidScopeUser = rpUser($company, [
        'performance.manage' => [['unsupported_scope', null]],
    ]);

    foreach ([$missingScopeUser, $invalidScopeUser] as $actor) {
        $this->actingAs($actor, 'sanctum')
            ->postJson(lcUrl($company, "workflow-instances/{$evaluation['workflow_instance_id']}/cancel"), [
                'reason' => 'Cancel with invalid permission scope metadata',
            ])->assertForbidden();
    }
});
