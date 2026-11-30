<?php

namespace App\Http\Requests\Employee;

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Deliberately does NOT accept branch_id/department_id/section_id/
 * unit_id/job_id/manager_id — those are current-organization fields and
 * must only change through TransferEmployeeAction (TransferEmployeeRequest
 * below), so a history row is always written alongside any organizational
 * change. Allowing them here would let a plain PATCH silently rewrite the
 * current snapshot without the mandatory history record
 * (docs/DATABASE.md §7 — "do not represent history only by overwriting
 * the current Employee row").
 */
class UpdateEmployeeRequest extends FormRequest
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
            'employees.update',
            $employeeId
        );
    }

    public function rules(): array
    {
        /** @var Company $company */
        $company = $this->route('company');
        $employeeId = (int) $this->route('employee');

        return [
            'employee_number' => [
                'sometimes', 'required', 'string', 'max:50',
                Rule::unique('employees', 'employee_number')->where('company_id', $company->id)->ignore($employeeId),
            ],
            'first_name' => ['sometimes', 'required', 'string', 'max:255'],
            'last_name' => ['sometimes', 'required', 'string', 'max:255'],
            'identity_number' => ['sometimes', 'nullable', 'string', 'max:50'],
            'father_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'mother_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'phone_number' => ['sometimes', 'nullable', 'string', 'max:30'],
            'status' => ['sometimes', 'string', Rule::in(['active', 'inactive'])],
            'employee_category' => ['sometimes', 'nullable', 'string', Rule::in(['permanent', 'temporary', 'contract', 'probation', 'part_time'])],

            'hire_date' => ['sometimes', 'nullable', 'date'],
            'work_start_date' => ['sometimes', 'nullable', 'date'],

            'current_salary' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'salary_currency' => ['sometimes', 'nullable', 'string', 'size:3'],

            'probation_start_date' => ['sometimes', 'nullable', 'date'],
            'probation_end_date' => ['sometimes', 'nullable', 'date', 'after_or_equal:probation_start_date'],
            'termination_date' => ['sometimes', 'nullable', 'date'],
        ];
    }
}
