<?php

namespace Database\Factories;

use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Domain\Attendance\Printing\Models\AttendancePrintJob;
use App\Domain\Company\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AttendancePrintJob>
 */
class AttendancePrintJobFactory extends Factory
{
    protected $model = AttendancePrintJob::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'raw_movement_id' => fn (array $attributes) => AttendanceRawMovement::factory()->create(['company_id' => $attributes['company_id']])->id,
            'status' => AttendancePrintJob::STATUS_PENDING,
            'max_attempts' => 5,
        ];
    }
}
