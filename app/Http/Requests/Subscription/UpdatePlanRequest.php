<?php

namespace App\Http\Requests\Subscription;

use App\Http\Requests\Subscription\Concerns\NormalizesPlanCurrency;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePlanRequest extends FormRequest
{
    use NormalizesPlanCurrency;

    public function authorize(): bool
    {
        return $this->user()?->hasPermission('platform.billing.manage') ?? false;
    }

    public function rules(): array
    {
        return [
            'code' => ['sometimes', 'required', 'string', 'max:100', Rule::unique('plans', 'code')->ignore($this->route('plan'))],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'price' => ['sometimes', 'required', 'numeric', 'min:0', 'decimal:0,2'],
            'currency' => ['sometimes', 'required', 'string', 'size:3', 'regex:/\A[A-Z]{3}\z/'],
            'billing_interval' => ['sometimes', 'required', Rule::in(['day', 'week', 'month', 'year'])],
            'billing_interval_count' => ['sometimes', 'required', 'integer', 'min:1', 'max:65535'],
            'status' => ['sometimes', 'required', Rule::in(['active', 'inactive'])],
            'features' => ['sometimes', 'array', 'max:100'],
            'features.*.key' => ['required', 'string', 'max:100', 'distinct'],
            'features.*.value' => ['present'],
            'limits' => ['sometimes', 'array', 'max:100'],
            'limits.*.key' => ['required', 'string', 'max:100', 'distinct'],
            'limits.*.value' => ['present', 'nullable', 'integer', 'min:0'],
        ];
    }
}
