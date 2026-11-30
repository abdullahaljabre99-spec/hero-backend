<?php

namespace App\Http\Resources;

use App\Domain\Workflow\Models\WorkflowDefinition;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin WorkflowDefinition */
class WorkflowDefinitionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'operation_type' => $this->operation_type,
            'name' => $this->name,
            'version' => $this->version,
            'status' => $this->status,
            'condition_sets' => $this->whenLoaded('conditionSets', fn () => $this->conditionSets->map(fn ($set) => [
                'id' => $set->id,
                'name' => $set->name,
                'priority' => $set->priority,
                'conditions' => $set->conditions,
                'is_default' => $set->is_default,
                'status' => $set->status,
                'steps' => $set->relationLoaded('steps') ? $set->steps->map(fn ($step) => [
                    'id' => $step->id,
                    'step_order' => $step->step_order,
                    'name' => $step->name,
                    'approver_strategy_type' => $step->approver_strategy_type,
                    'approver_strategy_config' => $step->approver_strategy_config,
                    'is_final_approval' => $step->is_final_approval,
                ]) : [],
            ])),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
