<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\FinancialRequest\Models\RepaymentPlan;
use App\Domain\FinancialRequest\Models\RepaymentPlanAdjustment;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<RepaymentPlanAdjustment> */
class RepaymentPlanAdjustmentFactory extends Factory
{
    protected $model = RepaymentPlanAdjustment::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'repayment_plan_id' => RepaymentPlan::factory(),
            'adjustment_type' => 'reschedule',
            'reason' => 'Employee request.',
            'previous_state' => [],
            'new_state' => [],
            'created_by_user_id' => 1,
        ];
    }
}
