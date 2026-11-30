<?php

namespace App\Http\Requests\FinancialRequest;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdjustRepaymentPlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in(['reschedule', 'amount_change'])],
            'reason' => ['required', 'string', 'max:2000'],
            'new_first_installment_date' => ['required_if:type,reschedule', 'date'],
            'new_installment_amount' => ['required_if:type,amount_change', 'numeric', 'gt:0'],
        ];
    }
}
