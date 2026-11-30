<?php

namespace App\Http\Requests\Subscription;

use Illuminate\Foundation\Http\FormRequest;

class CreateTrialSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('platform.billing.manage') ?? false;
    }

    public function rules(): array
    {
        return [
            'plan_id' => ['required', 'integer', 'exists:plans,id'],
            'starts_at' => ['required', 'date'],
            'trial_ends_at' => ['required', 'date', 'after:starts_at'],
        ];
    }
}
