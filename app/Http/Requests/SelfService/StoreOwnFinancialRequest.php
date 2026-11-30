<?php

namespace App\Http\Requests\SelfService;

use App\Application\Context\SelfServiceContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOwnFinancialRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $ctx = app(SelfServiceContext::class);

        return [
            'financial_request_type_id' => ['required', 'integer', Rule::exists('financial_request_types', 'id')->where('company_id', $ctx->companyId)],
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
