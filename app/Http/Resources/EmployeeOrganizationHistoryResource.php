<?php

namespace App\Http\Resources;

use App\Domain\Employee\Models\EmployeeOrganizationHistory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin EmployeeOrganizationHistory */
class EmployeeOrganizationHistoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'employee_id' => $this->employee_id,
            'previous_branch_id' => $this->previous_branch_id,
            'new_branch_id' => $this->new_branch_id,
            'previous_department_id' => $this->previous_department_id,
            'new_department_id' => $this->new_department_id,
            'previous_section_id' => $this->previous_section_id,
            'new_section_id' => $this->new_section_id,
            'previous_unit_id' => $this->previous_unit_id,
            'new_unit_id' => $this->new_unit_id,
            'previous_job_id' => $this->previous_job_id,
            'new_job_id' => $this->new_job_id,
            'previous_manager_id' => $this->previous_manager_id,
            'new_manager_id' => $this->new_manager_id,
            'effective_date' => $this->effective_date?->toDateString(),
            'reason' => $this->reason,
            'source_operation_id' => $this->source_operation_id,
            'source_operation_type' => $this->source_operation_type,
            'actor_user_id' => $this->actor_user_id,
            'created_at' => $this->created_at,
        ];
    }
}
