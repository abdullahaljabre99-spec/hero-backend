<?php

namespace App\Http\Requests\Organization;

use App\Domain\Company\Models\Company;
use App\Domain\Organization\Models\Branch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateBranchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        /** @var Company $company */
        $company = $this->route('company');
        /** @var Branch $branch */
        $branch = $this->route('branch');

        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'code' => [
                'sometimes', 'required', 'string', 'max:50',
                Rule::unique('branches', 'code')->where('company_id', $company->id)->ignore($branch->id),
            ],
            'status' => ['sometimes', 'string', Rule::in(['active', 'inactive'])],
            'address_line1' => ['sometimes', 'nullable', 'string', 'max:255'],
            'address_line2' => ['sometimes', 'nullable', 'string', 'max:255'],
            'city' => ['sometimes', 'nullable', 'string', 'max:120'],
            'state' => ['sometimes', 'nullable', 'string', 'max:120'],
            'country' => ['sometimes', 'nullable', 'string', 'max:120'],
            'postal_code' => ['sometimes', 'nullable', 'string', 'max:20'],
            'geofence_latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90', 'required_with:geofence_longitude'],
            'geofence_longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180', 'required_with:geofence_latitude'],
            'geofence_radius_meters' => ['sometimes', 'integer', 'between:10,2000'],
        ];
    }
}
