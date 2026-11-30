<?php

namespace App\Http\Requests\Organization;

use App\Domain\Company\Models\Company;
use App\Domain\Organization\Models\Job;
use App\Domain\Organization\Models\Unit;
use App\Http\Requests\Organization\Rules\BelongsToCompanyRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateJobRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        /** @var Company $company */
        $company = $this->route('company');
        /** @var Job $job */
        $job = $this->route('job');

        return [
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'code' => [
                'sometimes', 'required', 'string', 'max:50',
                Rule::unique('job_titles', 'code')->where('company_id', $company->id)->ignore($job->id),
            ],
            'level' => ['sometimes', 'nullable', 'string', 'max:50'],
            'status' => ['sometimes', 'string', Rule::in(['active', 'inactive'])],
            'unit_id' => ['sometimes', 'nullable', 'integer', new BelongsToCompanyRule(Unit::class, $company->id)],
        ];
    }
}
