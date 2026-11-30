<?php

namespace App\Application\Actions\Shift;

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Shift\Models\EmployeeScheduleAssignment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class BulkAssignSchedulesAction
{
    public function __construct(private readonly AssignScheduleAction $assignSchedule)
    {
    }

    /**
     * Create all selected employee assignments as one atomic operation.
     * AssignScheduleAction keeps the existing authorization and append-only
     * history behavior for each employee.
     *
     * @return Collection<int, EmployeeScheduleAssignment>
     */
    public function execute(Company $company, array $data): Collection
    {
        return DB::transaction(function () use ($company, $data) {
            $assignments = collect();
            $scheduleData = [
                'work_schedule_id' => $data['work_schedule_id'],
                'shift_id' => $data['shift_id'] ?? null,
                'effective_date' => $data['effective_date'],
            ];

            foreach ($data['employee_ids'] as $employeeId) {
                $employee = Employee::withoutGlobalScopes()
                    ->where('company_id', $company->id)
                    ->findOrFail($employeeId);

                $assignments->push($this->assignSchedule->execute($employee, $scheduleData));
            }

            return $assignments;
        });
    }
}
