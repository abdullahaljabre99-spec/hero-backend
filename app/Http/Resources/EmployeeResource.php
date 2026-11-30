<?php

namespace App\Http\Resources;

use App\Domain\Employee\Models\Employee;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Employee */
class EmployeeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'employee_number' => $this->employee_number,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'status' => $this->status,
            'employee_category' => $this->employee_category,
            'branch_id' => $this->branch_id,
            'department_id' => $this->department_id,
            'section_id' => $this->section_id,
            'unit_id' => $this->unit_id,
            'job_id' => $this->job_id,
            'manager_id' => $this->manager_id,
            'hire_date' => $this->hire_date?->toDateString(),
            'work_start_date' => $this->work_start_date?->toDateString(),
            // Pay fields are only exposed to holders of employees.pay.view / employees.pay.manage.
            'current_salary' => $this->when($this->canSeePay($request), fn () => $this->current_salary),
            'salary_currency' => $this->when($this->canSeePay($request), fn () => $this->salary_currency),
            'probation_start_date' => $this->probation_start_date?->toDateString(),
            'probation_end_date' => $this->probation_end_date?->toDateString(),
            'termination_date' => $this->termination_date?->toDateString(),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    private function canSeePay(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && $user->can('viewPay', $this->resource);
    }
}
