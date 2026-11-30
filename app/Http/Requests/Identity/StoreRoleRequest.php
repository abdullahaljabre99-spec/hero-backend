<?php

namespace App\Http\Requests\Identity;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreRoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        // company_id is resolved by the controller from the route
        // (company-scoped endpoint) or forced null (platform endpoint),
        // never trusted from client input.
        $companyId = $this->route('company')?->id;

        return [
            'name' => ['required', 'string', 'max:255'],
            'code' => [
                'required', 'string', 'max:50', 'not_regex:/^system-/i',
                ...($companyId !== null ? ['not_regex:/^platform-/i'] : []),
                Rule::unique('roles', 'code')->where(fn ($q) => $q->where('company_id', $companyId)),
            ],
            'status' => ['sometimes', 'string', Rule::in(['active', 'inactive'])],
        ];
    }
}
