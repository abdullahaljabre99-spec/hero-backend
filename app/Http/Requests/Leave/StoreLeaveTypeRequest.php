<?php

namespace App\Http\Requests\Leave;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreLeaveTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // enforced by LeaveTypePolicy in the controller
    }

    public function rules(): array
    {
        $companyId = $this->route('company');

        return [
            'name' => ['required', 'string', 'max:255'],
            'code' => [
                'required', 'string', 'max:50',
                Rule::unique('leave_types', 'code')->where('company_id', $companyId),
            ],
            'description' => ['nullable', 'string'],
            'is_paid' => ['boolean'],
            'deducts_balance' => ['boolean'],
            'annual_entitlement_days' => ['required', 'numeric', 'min:0'],
            'tenure_entitlement_rules' => ['nullable', 'array'],
            'tenure_entitlement_rules.*.minimum_years' => ['required', 'integer', 'min:0', 'distinct'],
            'tenure_entitlement_rules.*.annual_entitlement_days' => ['required', 'numeric', 'min:0'],
            'accrual_method' => ['required', Rule::in(['annual_grant', 'monthly_accrual'])],
            'carryover_rule' => ['required', Rule::in(['none', 'full', 'capped'])],
            'carryover_max_days' => ['nullable', 'numeric', 'min:0'],
            'minimum_request_days' => ['required', 'numeric', 'min:0.01'],
            'maximum_request_days' => ['nullable', 'numeric', 'min:0.01'],
            'half_day_allowed' => ['boolean'],
            'hourly_allowed' => ['boolean'],
            'hours_per_day' => ['required_if:hourly_allowed,true', 'numeric', 'gt:0', 'lte:24'],
            'attachment_required' => ['boolean'],
            'allowed_during_probation' => ['boolean'],
            'eligible_employee_categories' => ['nullable', 'array'],
            'workflow_operation_code' => ['required', Rule::in(['leave_request'])],
            'affects_payroll' => ['boolean'],
            'affects_attendance' => ['boolean'],
            'renewal_behavior' => ['required', Rule::in(['calendar_year', 'anniversary'])],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
        ];
    }
}
