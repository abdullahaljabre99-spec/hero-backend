<?php

namespace App\Http\Resources;

use App\Domain\Workflow\Enums\StepStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ServiceRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            'service_catalog_item_id' => $this->service_catalog_item_id,
            'service_name' => $this->service_name,
            'status' => $this->status->value,
            'submitted_data' => $this->submitted_data ?? [],
            'fields_snapshot' => $this->fields_snapshot ?? [],
            'attachment_policy' => $this->attachment_policy->value,
            'attachment_reference' => $this->attachment_reference,
            'sla_hours' => $this->sla_hours,
            'workflow_instance_id' => $this->workflow_instance_id,
            'workflow_instance' => $this->whenLoaded('workflowInstance', function () {
                $instance = $this->workflowInstance;
                $currentStep = $instance?->steps->first(fn ($step) => $step->status === StepStatus::Current);

                return $instance === null ? null : [
                    'id' => $instance->id,
                    'status' => $instance->status->value,
                    'current_step_order' => $instance->current_step_order,
                    'current_step_name' => $currentStep?->name,
                    'current_approver_user_id' => $currentStep?->resolved_approver_user_id,
                ];
            }),
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'due_at' => $this->due_at?->toIso8601String(),
            'is_overdue' => $this->isOverdue(),
            'decision_reason' => $this->decision_reason,
            'return_reason' => $this->return_reason,
            'completion_notes' => $this->completion_notes,
            'decided_at' => $this->decided_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $this->cancellation_reason,
            'created_at' => $this->created_at?->toIso8601String(),
            'timeline' => ServiceRequestEventResource::collection($this->whenLoaded('events')),
        ];
    }
}
