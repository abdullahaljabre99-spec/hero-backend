<?php

namespace App\Http\Requests\Overtime;

use App\Domain\Company\Models\Company;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * docs/WORKFLOWS.md §11 "Assignment data": employee, date, task, reason,
 * start, end, expected hours (derived, not accepted directly — see
 * CreateOvertimeAssignmentAction), notes, attachment. Eligibility/
 * conflict checks are domain logic, not validation rules.
 */
class StoreOvertimeAssignmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // enforced by OvertimeAssignmentPolicy in the controller
    }

    public function rules(): array
    {
        $company = $this->route('company');
        $companyId = $company instanceof Company ? $company->id : $company;

        return [
            'employee_id' => [
                'required', 'integer',
                Rule::exists('employees', 'id')->where('company_id', $companyId),
            ],
            'date' => ['required', 'date'],
            'task' => ['nullable', 'string', 'max:255'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'start_time' => ['required', 'date_format:H:i,H:i:s'],
            'end_time' => ['required', 'date_format:H:i,H:i:s'],
            'notes' => ['nullable', 'string', 'max:2000'],
            // F-11: client-supplied attachment paths are no longer accepted (never stored); this request type has no verified-upload link yet.
            'submit' => ['boolean'],
        ];
    }
}
