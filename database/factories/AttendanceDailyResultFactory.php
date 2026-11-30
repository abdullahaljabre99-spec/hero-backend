<?php

namespace Database\Factories;

use App\Domain\Attendance\Models\AttendanceDailyResult;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AttendanceDailyResult>
 */
class AttendanceDailyResultFactory extends Factory
{
    protected $model = AttendanceDailyResult::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'employee_id' => null,
            'date' => now()->toDateString(),
            'day_status' => AttendanceDailyResult::STATUS_PRESENT,
            'calculation_version' => 1,
            'conflict_status' => 'clean',
            'calculated_at' => now(),
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (AttendanceDailyResult $result): void {
            if ($result->employee_id === null) {
                $result->employee_id = Employee::factory()
                    ->create([
                        'company_id' => $result->company_id,
                    ])
                    ->id;
            }
        });
    }
}
