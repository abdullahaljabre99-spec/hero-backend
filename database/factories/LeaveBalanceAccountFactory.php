<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Leave\Models\LeaveBalanceAccount;
use App\Domain\Leave\Models\LeaveType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LeaveBalanceAccount>
 */
class LeaveBalanceAccountFactory extends Factory
{
    protected $model = LeaveBalanceAccount::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'employee_id' => Employee::factory(),
            'leave_type_id' => LeaveType::factory(),
            'period_year' => now()->year,
            'opening_days' => 0,
            'entitlement_days' => 21,
            'earned_days' => 0,
            'carried_days' => 0,
            'used_days' => 0,
            'reserved_days' => 0,
            'adjustment_days' => 0,
            'available_days' => 21,
        ];
    }
}
