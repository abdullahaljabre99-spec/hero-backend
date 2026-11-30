<?php

namespace App\Http\Requests\Employee;

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Organization\Models\Department;
use App\Domain\Organization\Models\Job;
use App\Domain\Organization\Models\Section;
use App\Domain\Organization\Models\Unit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class TransferEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $company = $this->route('company');
        $employeeId = filter_var($this->route('employee'), FILTER_VALIDATE_INT);

        if ($user === null || ! $company instanceof Company || $employeeId === false) {
            return false;
        }

        $employeeExistsInCompany = Employee::query()
            ->where('company_id', $company->id)
            ->whereKey($employeeId)
            ->exists();

        if (! $employeeExistsInCompany) {
            abort(404, 'The requested resource was not found.');
        }

        return app(ReportAccess::class)->canSeeEmployee(
            $user,
            $company->id,
            'employees.transfer',
            $employeeId
        );
    }

    public function rules(): array
    {
        /** @var Company $company */
        $company = $this->route('company');

        return [
            'branch_id' => [
                'sometimes', 'nullable', 'integer',
                Rule::exists('branches', 'id')->where('company_id', $company->id),
            ],
            'department_id' => [
                'sometimes', 'nullable', 'integer',
                Rule::exists('departments', 'id')->where('company_id', $company->id),
            ],
            'section_id' => [
                'sometimes', 'nullable', 'integer',
                Rule::exists('sections', 'id')->where('company_id', $company->id),
            ],
            'unit_id' => [
                'sometimes', 'nullable', 'integer',
                Rule::exists('units', 'id')->where('company_id', $company->id),
            ],
            'job_id' => [
                'sometimes', 'nullable', 'integer',
                Rule::exists('job_titles', 'id')->where('company_id', $company->id),
            ],
            'manager_id' => [
                'sometimes', 'nullable', 'integer',
                Rule::exists('employees', 'id')->where('company_id', $company->id),
            ],
            'effective_date' => ['required', 'date'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    /**
     * Compare the merged organization with the current employee snapshot.
     * Omitted values remain unchanged, while an explicit null can clear a
     * populated field. The Action repeats the no-op guard before any writes.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $fields = ['branch_id', 'department_id', 'section_id', 'unit_id', 'job_id', 'manager_id'];
            $input = $this->all();
            $providedFields = array_intersect($fields, array_keys($input));

            if ($providedFields === []) {
                $validator->errors()->add('branch_id', 'At least one organizational field must be provided for a transfer.');

                return;
            }

            foreach ($fields as $field) {
                if ($validator->errors()->has($field)) {
                    return;
                }
            }

            /** @var Company $company */
            $company = $this->route('company');
            $employeeId = filter_var($this->route('employee'), FILTER_VALIDATE_INT);
            $employee = $employeeId === false
                ? null
                : Employee::query()
                    ->where('company_id', $company->id)
                    ->find($employeeId);

            if ($employee === null) {
                $validator->errors()->add('employee', 'The selected employee is invalid.');

                return;
            }

            $organization = [];
            foreach ($fields as $field) {
                $value = array_key_exists($field, $input)
                    ? $input[$field]
                    : $employee->getAttribute($field);
                $organization[$field] = $value === null ? null : (int) $value;
            }

            $hasOrganizationChange = false;
            foreach ($fields as $field) {
                $current = $employee->getAttribute($field);
                $current = $current === null ? null : (int) $current;
                if ($organization[$field] !== $current) {
                    $hasOrganizationChange = true;
                    break;
                }
            }

            if (! $hasOrganizationChange) {
                $validator->errors()->add('branch_id', "At least one organizational value must differ from the employee's current organization.");

                return;
            }

            $hierarchyFields = ['branch_id', 'department_id', 'section_id', 'unit_id', 'job_id'];
            if (array_intersect($hierarchyFields, $providedFields) === []) {
                return;
            }

            $department = $organization['department_id'] === null
                ? null
                : Department::query()
                    ->where('company_id', $company->id)
                    ->find($organization['department_id']);
            if ($department !== null
                && $department->branch_id !== null
                && ($organization['branch_id'] === null
                    || (int) $department->branch_id !== $organization['branch_id'])) {
                $validator->errors()->add('department_id', 'The selected department does not belong to the selected branch.');
            }

            $section = $organization['section_id'] === null
                ? null
                : Section::query()
                    ->where('company_id', $company->id)
                    ->find($organization['section_id']);
            if ($section !== null
                && ($organization['department_id'] === null
                    || (int) $section->department_id !== $organization['department_id'])) {
                $validator->errors()->add('section_id', 'The selected section does not belong to the selected department.');
            }

            $unit = $organization['unit_id'] === null
                ? null
                : Unit::query()
                    ->where('company_id', $company->id)
                    ->find($organization['unit_id']);
            if ($unit !== null
                && ($organization['section_id'] === null
                    || (int) $unit->section_id !== $organization['section_id'])) {
                $validator->errors()->add('unit_id', 'The selected unit does not belong to the selected section.');
            }

            $job = $organization['job_id'] === null
                ? null
                : Job::query()
                    ->where('company_id', $company->id)
                    ->find($organization['job_id']);
            if ($job !== null
                && $job->unit_id !== null
                && ($organization['unit_id'] === null
                    || (int) $job->unit_id !== $organization['unit_id'])) {
                $validator->errors()->add('job_id', 'The selected job does not belong to the selected unit.');
            }
        });
    }
}
