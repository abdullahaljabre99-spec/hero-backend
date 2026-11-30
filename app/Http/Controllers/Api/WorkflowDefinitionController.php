<?php

namespace App\Http\Controllers\Api;

use App\Domain\Company\Models\Company;
use App\Domain\Workflow\Models\WorkflowDefinition;
use App\Domain\Workflow\Services\WorkflowDefinitionValidator;
use App\Http\Controllers\Controller;
use App\Http\Requests\Workflow\StoreWorkflowDefinitionRequest;
use App\Http\Requests\Workflow\UpdateWorkflowDefinitionRequest;
use App\Http\Resources\WorkflowDefinitionResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

class WorkflowDefinitionController extends Controller
{
    public function index(Company $company)
    {
        $this->authorize('viewAny', WorkflowDefinition::class);

        return WorkflowDefinitionResource::collection(
            $company->workflowDefinitions()->with('conditionSets.steps')->paginate()
        );
    }

    public function store(StoreWorkflowDefinitionRequest $request, Company $company)
    {
        $this->authorize('create', WorkflowDefinition::class);

        $data = $request->validated();
        $operationType = filled($data['operation_type'] ?? null)
            ? (string) $data['operation_type']
            : 'custom_workflow_' . Str::lower(Str::ulid());

        $definition = DB::transaction(function () use ($data, $company, $operationType) {
            $definition = $company->workflowDefinitions()->create([
                'operation_type' => $operationType,
                'name' => $data['name'],
                'version' => $data['version'] ?? 1,
                'status' => $data['status'] ?? 'active',
            ]);

            foreach ($data['condition_sets'] as $setData) {
                $conditionSet = $definition->conditionSets()->create([
                    'name' => $setData['name'],
                    'priority' => $setData['priority'] ?? 0,
                    'conditions' => $setData['conditions'] ?? null,
                    'is_default' => $setData['is_default'] ?? false,
                    'status' => 'active',
                ]);

                foreach ($setData['steps'] as $stepData) {
                    $conditionSet->steps()->create([
                        'step_order' => $stepData['step_order'],
                        'name' => $stepData['name'],
                        'approver_strategy_type' => $stepData['approver_strategy_type'],
                        'approver_strategy_config' => $stepData['approver_strategy_config'] ?? null,
                        'is_final_approval' => $stepData['is_final_approval'] ?? false,
                    ]);
                }
            }

            return $definition;
        });

        return WorkflowDefinitionResource::make($definition->load('conditionSets.steps'))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Company $company, WorkflowDefinition $workflowDefinition)
    {
        $this->authorize('view', $workflowDefinition);

        return WorkflowDefinitionResource::make($workflowDefinition->load('conditionSets.steps'));
    }

    public function update(UpdateWorkflowDefinitionRequest $request, Company $company, WorkflowDefinition $workflowDefinition)
    {
        $this->authorize('update', $workflowDefinition);

        $data = $request->validated();

        // Activation re-validates the stored structure: an inconsistent definition can never become
        // (or stay) active through a status flip.
        if (($data['status'] ?? $workflowDefinition->status) === 'active') {
            $errors = app(WorkflowDefinitionValidator::class)->validateDefinition($workflowDefinition, 'active');
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
        }

        $workflowDefinition->update($data);

        return WorkflowDefinitionResource::make($workflowDefinition->fresh('conditionSets.steps'));
    }

    public function destroy(Company $company, WorkflowDefinition $workflowDefinition)
    {
        $this->authorize('delete', $workflowDefinition);

        $workflowDefinition->delete();

        return response()->json(null, 204);
    }
}
