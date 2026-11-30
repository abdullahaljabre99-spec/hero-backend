<?php

namespace App\Http\Requests\Platform;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class ProvisionCompanyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // enforced by CompanyPolicy::provision in the controller
    }

    public function rules(): array
    {
        return [
            'company.name' => ['required', 'string', 'max:255'],
            'company.code' => ['required', 'string', 'max:50', 'unique:companies,code'],
            'admin.name' => ['required', 'string', 'max:255'],
            'admin.email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'admin.phone' => ['required', 'string', 'max:30'],
            'admin.address' => ['required', 'string', 'max:1000'],
            // Never echoed back; hashed immediately. Deliver it to the administrator through a secure channel.
            'admin.password' => ['required', 'string', Password::min(12)->letters()->numbers()],
        ];
    }
}
