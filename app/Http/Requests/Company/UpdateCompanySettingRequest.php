<?php

namespace App\Http\Requests\Company;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Only global settings fields are accepted here — never domain policy
 * fields (leave rules, payroll components, etc.). See docs/ARCHITECTURE.md
 * §6A / ADR-7.
 */
class UpdateCompanySettingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'timezone' => ['sometimes', 'required', 'string', 'max:64', 'timezone'],
            'locale' => ['sometimes', 'required', 'string', 'max:10'],
            'date_format' => ['sometimes', 'required', 'string', 'max:32'],
            'time_format' => ['sometimes', 'required', 'string', 'max:32'],
            'default_currency' => ['sometimes', 'required', 'string', 'size:3'],
            'fiscal_year_start_month' => ['sometimes', 'required', 'integer', 'between:1,12'],
            'fiscal_year_start_day' => ['sometimes', 'required', 'integer', 'between:1,31'],
        ];
    }
}
