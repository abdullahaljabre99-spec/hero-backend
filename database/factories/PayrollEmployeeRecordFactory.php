<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\PayrollPeriod;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PayrollEmployeeRecord> */
class PayrollEmployeeRecordFactory extends Factory
{
    protected $model = PayrollEmployeeRecord::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'payroll_period_id' => PayrollPeriod::factory(),
            'employee_id' => Employee::factory(),
            'currency' => 'USD',
            'base_salary_amount' => 0,
            'allowances_total' => 0,
            'overtime_total' => 0,
            'incentives_total' => 0,
            'commissions_total' => 0,
            'other_additions_total' => 0,
            'deductions_total' => 0,
            'advances_total' => 0,
            'loans_total' => 0,
            'gross_amount' => 0,
            'net_amount' => 0,
            'calculation_version' => 0,
            'status' => 'pending',
        ];
    }

    public function calculated(): static
    {
        return $this->state(fn () => [
            'status' => 'calculated',
            'calculation_version' => 1,
            'calculated_at' => now(),
        ]);
    }
}
