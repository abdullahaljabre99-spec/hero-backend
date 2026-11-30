<?php

namespace App\Application\Actions\Shift;

use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Shift\Models\EmployeeScheduleAssignment;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class AssignScheduleAction
{
    /**
     * Closes out the employee's current open-ended assignment (sets its
     * end_date to the day before the new effective_date) and creates a
     * new assignment row — never edits work_schedule_id/shift_id on an
     * existing row in place, matching the append-only pattern used for
     * employee_organization_histories.
     */
    public function execute(Employee $employee, array $data): EmployeeScheduleAssignment
    {
        $actorId = auth()->id();
        if ($actorId === null) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        $employeeId = (int) $employee->id;
        $companyId = (int) $employee->company_id;

        return DB::transaction(function () use ($actorId, $employeeId, $companyId, $data) {
            $actor = User::withoutGlobalScopes()
                ->lockForUpdate()
                ->findOrFail($actorId);
            $lockedEmployee = Employee::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->lockForUpdate()
                ->findOrFail($employeeId);

            Gate::forUser($actor)->authorize('create', [
                EmployeeScheduleAssignment::class,
                $lockedEmployee,
            ]);

            $validated = Validator::make($data, [
                'work_schedule_id' => [
                    'required',
                    'integer',
                    Rule::exists('work_schedules', 'id')->where('company_id', $lockedEmployee->company_id),
                ],
                'shift_id' => [
                    'sometimes',
                    'nullable',
                    'integer',
                    Rule::exists('shifts', 'id')->where('company_id', $lockedEmployee->company_id),
                ],
                'effective_date' => ['required', 'date'],
            ])->validate();

            EmployeeScheduleAssignment::query()
                ->where('company_id', $lockedEmployee->company_id)
                ->where('employee_id', $lockedEmployee->id)
                ->whereNull('end_date')
                ->update([
                    'end_date' => Carbon::parse($validated['effective_date'])->subDay()->toDateString(),
                ]);

            return EmployeeScheduleAssignment::create(array_merge($validated, [
                'company_id' => $lockedEmployee->company_id,
                'employee_id' => $lockedEmployee->id,
            ]));
        });
    }
}
