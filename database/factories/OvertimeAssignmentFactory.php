<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Overtime\Models\OvertimeAssignment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OvertimeAssignment>
 */
class OvertimeAssignmentFactory extends Factory
{
    protected $model = OvertimeAssignment::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'employee_id' => Employee::factory(),
            'date' => now()->addDay()->toDateString(),
            'task' => 'Month-end closing support',
            'reason' => $this->faker->sentence(),
            'start_time' => '18:00:00',
            'end_time' => '20:00:00',
            'expected_minutes' => 120,
            'notes' => null,
            'attachment_path' => null,
            'status' => 'pending_hr',
            'assigned_by_user_id' => null,
            'submitted_at' => now(),
        ];
    }

    public function draft(): static
    {
        return $this->state(fn () => ['status' => 'draft', 'submitted_at' => null]);
    }

    public function approved(): static
    {
        return $this->state(fn () => [
            'status' => 'approved',
            'decided_at' => now(),
        ]);
    }

    public function rejected(): static
    {
        return $this->state(fn () => [
            'status' => 'rejected',
            'decided_at' => now(),
            'decision_reason' => 'Not enough workload to justify overtime.',
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(fn () => [
            'status' => 'cancelled',
            'cancelled_at' => now(),
        ]);
    }
}
