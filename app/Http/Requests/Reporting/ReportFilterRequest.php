<?php

namespace App\Http\Requests\Reporting;

use App\Application\DTOs\Reporting\ReportFilters;
use App\Application\Queries\Reporting\ReportRunner;
use App\Domain\Company\Models\Company;
use App\Domain\Reporting\Reporting;
use App\Domain\Reporting\Services\ReportRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Authorizes BEFORE validating (so a caller without permission learns nothing
 * from validation messages) and validates the documented filters. The company
 * is the route company; a client-supplied company id is never read.
 */
class ReportFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        $report = app(ReportRegistry::class)->find((string) $this->route('report'));
        if ($report === null) {
            throw new NotFoundHttpException;
        }

        $company = $this->route('company');

        return $company instanceof Company
            && $this->user()->can($this->isExport() ? 'exportReport' : 'viewReport', [Reporting::class, $company, $report]);
    }

    public function rules(): array
    {
        $report = app(ReportRegistry::class)->find((string) $this->route('report'));
        $period = $report->usesPeriod();

        return [
            'from' => $period ? ['required', 'date_format:Y-m-d'] : ['prohibited'],
            'to' => $period ? ['required', 'date_format:Y-m-d', 'after_or_equal:from'] : ['nullable', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'department_id' => ['nullable', 'integer', 'min:1'],
            'section_id' => ['nullable', 'integer', 'min:1'],
            'job_id' => ['nullable', 'integer', 'min:1'],
            'employee_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $from = $this->input('from');
            $to = $this->input('to');

            if ($validator->errors()->isEmpty() && $from && $to
                && CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) >= ReportRunner::MAX_PERIOD_DAYS) {
                $validator->errors()->add('to', 'The period may not exceed '.ReportRunner::MAX_PERIOD_DAYS.' days.');
            }
        }];
    }

    public function filters(): ReportFilters
    {
        return ReportFilters::fromValidated($this->validated());
    }

    private function isExport(): bool
    {
        return $this->route()?->getName() === 'reports.export';
    }
}
