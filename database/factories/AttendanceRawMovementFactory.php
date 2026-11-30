<?php

namespace Database\Factories;

use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AttendanceRawMovement>
 */
class AttendanceRawMovementFactory extends Factory
{
    protected $model = AttendanceRawMovement::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'employee_id' => null,
            'occurred_at' => now(),
            'movement_type' => 'in',
            'source' => 'manual',
            'external_event_id' => (string) $this->faker->unique()->uuid(),
            'status' => 'received',
            'imported_at' => now(),
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (AttendanceRawMovement $movement): void {
            if ($movement->employee_id === null) {
                $movement->employee_id = Employee::factory()
                    ->create([
                        'company_id' => $movement->company_id,
                    ])
                    ->id;
            }
        });
    }
}
