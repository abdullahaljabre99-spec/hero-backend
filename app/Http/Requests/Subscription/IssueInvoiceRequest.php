<?php

namespace App\Http\Requests\Subscription;

use Illuminate\Foundation\Http\FormRequest;

class IssueInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('platform.billing.manage') ?? false;
    }

    public function rules(): array
    {
        return [
            'due_at' => ['required', 'date', 'after_or_equal:today'],
        ];
    }
}
