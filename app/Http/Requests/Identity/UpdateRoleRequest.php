<?php

namespace App\Http\Requests\Identity;

use App\Domain\Identity\Models\Role;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateRoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        /** @var Role $role */
        $role = $this->route('role');
        $codeRules = [
            'sometimes', 'required', 'string', 'max:50',
            Rule::unique('roles', 'code')
                ->where(fn ($q) => $q->where('company_id', $role->company_id))
                ->ignore($role->id),
        ];
        if ($role->company_id !== null) {
            $codeRules[] = 'not_regex:/^platform-/i';
        }

        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'code' => $codeRules,
            'status' => ['sometimes', 'string', Rule::in(['active', 'inactive'])],
        ];
    }
}
