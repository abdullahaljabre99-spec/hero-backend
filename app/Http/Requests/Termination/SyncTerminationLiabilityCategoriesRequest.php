<?php

namespace App\Http\Requests\Termination;

use App\Domain\Termination\Enums\SettlementCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SyncTerminationLiabilityCategoriesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'categories' => ['present', 'array'],
            'categories.*.financial_request_type_id' => ['required', 'integer', 'distinct'],
            'categories.*.category' => ['required', 'string', Rule::in(SettlementCategory::liabilityCategories())],
        ];
    }
}
