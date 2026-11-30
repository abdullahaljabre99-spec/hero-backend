<?php

namespace App\Http\Requests\Termination;

use Illuminate\Foundation\Http\FormRequest;

class UpdateTerminationSettingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'block_on_outstanding_liabilities' => ['required', 'boolean'],
            // null = system default list; [] = company declares none apply.
            'required_entitlements' => ['sometimes', 'nullable', 'array', 'max:20'],
            'required_entitlements.*' => ['string', 'max:60', 'regex:/^[a-z0-9_]+$/', 'distinct'],
        ];
    }
}
