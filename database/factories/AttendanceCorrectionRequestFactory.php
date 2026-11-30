<?php

namespace Database\Factories;

use App\Domain\Attendance\Models\AttendanceCorrectionRequest;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AttendanceCorrectionRequest>
 */
class AttendanceCorrectionRequestFactory extends Factory
{
    protected $model = AttendanceCorrectionRequest::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'date' => now()->toDateString(),
            'correction_type' => AttendanceCorrectionRequest::TYPE_ADD_OUT,
            'new_time' => now(),
            'reason' => $this->faker->sentence(),
            'status' => AttendanceCorrectionRequest::STATUS_SUBMITTED,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (AttendanceCorrectionRequest $correction): void {
            if ($correction->employee_id === null) {
                $correction->employee_id = Employee::factory()
                    ->create(['company_id' => $correction->company_id])
                    ->id;
            }
        });
    }
}
