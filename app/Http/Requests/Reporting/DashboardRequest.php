<?php

namespace App\Http\Requests\Reporting;

use App\Application\Queries\Reporting\ReportRunner;
use App\Domain\Company\Models\Company;
use App\Domain\Reporting\Reporting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class DashboardRequest extends FormRequest
{
    public function authorize(): bool
    {
        $company = $this->route('company');

        return $company instanceof Company
            && $this->user()->can('viewDashboard', [Reporting::class, $company]);
    }

    public function rules(): array
    {
        return [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'department_id' => ['nullable', 'integer', 'min:1'],
            'section_id' => ['nullable', 'integer', 'min:1'],
            'job_id' => ['nullable', 'integer', 'min:1'],
            'employee_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isEmpty()
                && CarbonImmutable::parse($this->input('from'))->diffInDays(CarbonImmutable::parse($this->input('to'))) >= ReportRunner::MAX_PERIOD_DAYS) {
                $validator->errors()->add('to', 'The period may not exceed '.ReportRunner::MAX_PERIOD_DAYS.' days.');
            }
        }];
    }
}
