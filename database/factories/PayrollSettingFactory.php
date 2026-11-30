<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Payroll\Models\PayrollSetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PayrollSetting> */
class PayrollSettingFactory extends Factory
{
    protected $model = PayrollSetting::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'standard_month_days' => 30,
            'standard_hours_per_day' => 8,
            'overtime_rate_multiplier' => 1.0,
            'abnormal_salary_variance_percent' => 30,
            'block_on_missing_salary' => true,
            'block_on_missing_attendance' => false,
            'block_on_abnormal_salary' => false,
            'block_on_unapproved_overtime' => false,
            'block_on_loan_without_repayment_plan' => false,
        ];
    }
}
