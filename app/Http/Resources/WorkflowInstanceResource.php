<?php

namespace App\Http\Resources;

use App\Domain\Workflow\Models\WorkflowInstance;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin WorkflowInstance */
class WorkflowInstanceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'workflow_definition_id' => $this->workflow_definition_id,
            'workflow_condition_set_id' => $this->workflow_condition_set_id,
            'subject_type' => $this->subject_type,
            'subject_id' => $this->subject_id,
            'operation_type' => $this->operation_type,
            'status' => $this->status->value,
            'current_step_order' => $this->current_step_order,
            'created_by' => $this->created_by,
            'started_at' => $this->started_at,
            'completed_at' => $this->completed_at,
            'steps' => $this->whenLoaded('steps', fn () => $this->steps->map(fn ($step) => [
                'step_order' => $step->step_order,
                'name' => $step->name,
                'approver_strategy_type' => $step->approver_strategy_type,
                'is_final_approval' => $step->is_final_approval,
                'status' => $step->status->value,
                'resolution_status' => $step->resolution_status->value,
                'resolved_approver_user_id' => $step->resolved_approver_user_id,
                'resolution_error' => $step->resolution_error,
                'acted_by' => $step->acted_by,
                'acted_at' => $step->acted_at,
            ])),
            'actions' => $this->whenLoaded('actions', fn () => $this->actions->map(fn ($action) => [
                'action' => $action->action->value,
                'actor_user_id' => $action->actor_user_id,
                'reason' => $action->reason,
                'from_status' => $action->from_status,
                'to_status' => $action->to_status,
                'created_at' => $action->created_at,
            ])),
        ];
    }
}
