<?php

namespace App\Http\Requests\Termination;

use App\Domain\Termination\Enums\ClearanceItemStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ResolveClearanceItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['required', 'string', Rule::in(array_column(ClearanceItemStatus::cases(), 'value'))],
            'notes' => ['nullable', 'string', 'max:5000'],
            'resolved_on' => ['nullable', 'date_format:Y-m-d'],
            'deduction_amount' => ['nullable', 'numeric', 'gt:0', 'max:999999999999'],
            'deduction_currency' => ['nullable', 'string', 'size:3'],
            'supporting_document_id' => ['nullable', 'integer'],
            'supporting_reference' => ['nullable', 'string', 'max:255'],
        ];
    }
}
