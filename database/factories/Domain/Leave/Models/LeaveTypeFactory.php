<?php

namespace Database\Factories\Domain\Leave\Models;

use App\Domain\Company\Models\Company;
use App\Domain\Leave\Models\LeaveType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LeaveType>
 */
class LeaveTypeFactory extends Factory
{
    protected $model = LeaveType::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'name' => $this->faker->randomElement(['Annual Leave', 'Sick Leave', 'Unpaid Leave', 'Maternity Leave', 'Paternity Leave']),
            'code' => strtoupper($this->faker->unique()->lexify('LT-????')),
            'description' => $this->faker->sentence(),
            'is_paid' => true,
            'deducts_balance' => true,
            'annual_entitlement_days' => 21,
            'accrual_method' => 'annual_grant',
            'carryover_rule' => 'capped',
            'carryover_max_days' => 5,
            'minimum_request_days' => 0.5,
            'maximum_request_days' => null,
            'half_day_allowed' => true,
            'attachment_required' => false,
            'allowed_during_probation' => false,
            'eligible_employee_categories' => null,
            'workflow_operation_code' => 'leave_request',
            'affects_payroll' => true,
            'affects_attendance' => true,
            'renewal_behavior' => 'calendar_year',
            'status' => 'active',
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['status' => 'inactive']);
    }

    public function unpaid(): static
    {
        return $this->state(fn () => ['is_paid' => false, 'deducts_balance' => false]);
    }
}
