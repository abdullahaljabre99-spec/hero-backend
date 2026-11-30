<?php

namespace App\Http\Requests\Leave;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdjustLeaveBalanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // enforced by LeaveBalanceAccountPolicy in the controller
    }

    public function rules(): array
    {
        $companyId = $this->route('company');

        return [
            'employee_id' => [
                'required', 'integer',
                Rule::exists('employees', 'id')->where('company_id', $companyId),
            ],
            'leave_type_id' => [
                'required', 'integer',
                Rule::exists('leave_types', 'id')->where('company_id', $companyId),
            ],
            'period_year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'signed_days' => ['required', 'numeric', 'not_in:0'],
            'reason' => ['required', 'string', 'max:2000'],
        ];
    }
}
