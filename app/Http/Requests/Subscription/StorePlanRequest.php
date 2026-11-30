<?php

namespace App\Http\Requests\Subscription;

use App\Http\Requests\Subscription\Concerns\NormalizesPlanCurrency;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePlanRequest extends FormRequest
{
    use NormalizesPlanCurrency;

    public function authorize(): bool
    {
        return $this->user()?->hasPermission('platform.billing.manage') ?? false;
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:100', Rule::unique('plans', 'code')],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'price' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'currency' => ['required', 'string', 'size:3', 'regex:/\A[A-Z]{3}\z/'],
            'billing_interval' => ['required', Rule::in(['day', 'week', 'month', 'year'])],
            'billing_interval_count' => ['required', 'integer', 'min:1', 'max:65535'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
            'features' => ['sometimes', 'array', 'max:100'],
            'features.*.key' => ['required', 'string', 'max:100', 'distinct'],
            'features.*.value' => ['present'],
            'limits' => ['sometimes', 'array', 'max:100'],
            'limits.*.key' => ['required', 'string', 'max:100', 'distinct'],
            'limits.*.value' => ['present', 'nullable', 'integer', 'min:0'],
        ];
    }
}
