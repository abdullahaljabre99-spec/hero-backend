<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Shift\Models\EmployeeScheduleAssignment;
use App\Domain\Shift\Models\WorkSchedule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeScheduleAssignment>
 */
class EmployeeScheduleAssignmentFactory extends Factory
{
    protected $model = EmployeeScheduleAssignment::class;

    public function definition(): array
    {
        $company = Company::factory()->create();

        return [
            'company_id' => $company->id,
            'employee_id' => Employee::factory()->create(['company_id' => $company->id])->id,
            'work_schedule_id' => WorkSchedule::factory()->create(['company_id' => $company->id])->id,
            'effective_date' => now()->subMonths(1)->toDateString(),
            'end_date' => null,
        ];
    }
}
