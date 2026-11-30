<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Overtime\Models\OvertimeAssignment;
use App\Domain\Overtime\Models\OvertimeResult;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OvertimeResult>
 */
class OvertimeResultFactory extends Factory
{
    protected $model = OvertimeResult::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'overtime_assignment_id' => OvertimeAssignment::factory(),
            'employee_id' => Employee::factory(),
            'date' => now()->toDateString(),
            'shift_id' => null,
            'attendance_daily_result_id' => null,
            'expected_minutes' => 120,
            'actual_minutes' => null,
            'approved_minutes' => null,
            'day_type' => 'normal',
            'calculation_method' => 'v1',
            'calculation_version' => 0,
            'status' => 'pending_calculation',
            'calculated_at' => null,
        ];
    }

    public function pendingHoursApproval(): static
    {
        return $this->state(fn () => [
            'actual_minutes' => 90,
            'status' => 'pending_hours_approval',
            'calculation_version' => 1,
            'calculated_at' => now(),
        ]);
    }

    public function approvedForPayroll(): static
    {
        return $this->state(fn () => [
            'actual_minutes' => 90,
            'approved_minutes' => 90,
            'status' => 'approved_for_payroll',
            'calculation_version' => 1,
            'calculated_at' => now(),
            'hours_decided_at' => now(),
            'payroll_ready_at' => now(),
        ]);
    }

    public function insufficientEvidence(): static
    {
        return $this->state(fn () => [
            'actual_minutes' => 0,
            'status' => 'insufficient_evidence',
            'calculation_version' => 1,
            'calculated_at' => now(),
            'rejection_reason' => 'No attendance punches were found for this employee on the assignment date.',
        ]);
    }
}
