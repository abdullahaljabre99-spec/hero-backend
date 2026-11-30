<?php

namespace App\Http\Requests\FinancialRequest;

use Illuminate\Foundation\Http\FormRequest;

class StoreFinancialRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'employee_id' => ['required', 'integer'],
            'financial_request_type_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'currency' => ['required', 'string', 'size:3'],
            'reason' => ['required', 'string', 'max:2000'],
            'request_date' => ['required', 'date'],
            'installments_count' => ['required', 'integer', 'min:1'],
            'installment_amount' => ['required', 'numeric', 'gt:0'],
            'first_installment_date' => ['required', 'date'],
            'attachment_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
