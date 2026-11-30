<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\PayrollWarning;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PayrollWarning> */
class PayrollWarningFactory extends Factory
{
    protected $model = PayrollWarning::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'payroll_employee_record_id' => PayrollEmployeeRecord::factory(),
            'type' => 'employee_without_salary',
            'message' => 'This employee has no base salary configured.',
            'blocks_approval' => true,
            'resolved' => false,
        ];
    }
}
