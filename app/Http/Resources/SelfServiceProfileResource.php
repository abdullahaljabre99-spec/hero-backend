<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The employee's own profile. Deliberately an allow-list: salary figures are
 * NOT part of the profile (they are reachable only through payslips), and no
 * internal/ownership columns beyond identity of the organizational placement.
 */
class SelfServiceProfileResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee_number' => $this->employee_number,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'status' => $this->status,
            'hire_date' => $this->hire_date?->toDateString(),
            'work_start_date' => $this->work_start_date?->toDateString(),
            'probation_start_date' => $this->probation_start_date?->toDateString(),
            'probation_end_date' => $this->probation_end_date?->toDateString(),
            'termination_date' => $this->termination_date?->toDateString(),
            'branch' => $this->branch ? ['id' => $this->branch->id, 'name' => $this->branch->name] : null,
            'department' => $this->department ? ['id' => $this->department->id, 'name' => $this->department->name] : null,
            'section' => $this->section ? ['id' => $this->section->id, 'name' => $this->section->name] : null,
            'job' => $this->job ? ['id' => $this->job->id, 'name' => $this->job->title ?? null] : null,
            'manager' => $this->manager ? [
                'id' => $this->manager->id,
                'name' => trim($this->manager->first_name.' '.$this->manager->last_name),
            ] : null,
        ];
    }
}
