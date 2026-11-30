<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Payroll\Enums\PayrollLineSourceType;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\PayrollLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PayrollLine> */
class PayrollLineFactory extends Factory
{
    protected $model = PayrollLine::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'payroll_employee_record_id' => PayrollEmployeeRecord::factory(),
            'source_type' => PayrollLineSourceType::BASE_SALARY,
            'source_id' => null,
            'payroll_component_id' => null,
            'description' => 'Base salary',
            'direction' => 'addition',
            'amount' => 1000,
            'currency' => 'USD',
            'amount_in_period_currency' => 1000,
            'exchange_rate' => null,
            'exchange_rate_source' => null,
            'calculation_metadata' => null,
        ];
    }
}
