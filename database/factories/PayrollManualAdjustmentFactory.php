<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\PayrollManualAdjustment;
use App\Domain\Payroll\Models\PayrollPeriod;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PayrollManualAdjustment> */
class PayrollManualAdjustmentFactory extends Factory
{
    protected $model = PayrollManualAdjustment::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'payroll_period_id' => PayrollPeriod::factory(),
            'payroll_employee_record_id' => PayrollEmployeeRecord::factory(),
            'previous_value' => 0,
            'new_value' => 50,
            'delta' => 50,
            'direction' => 'addition',
            'reason' => 'Reimbursement approved by HR.',
            'created_by_user_id' => 1,
            'created_at' => now(),
        ];
    }
}
