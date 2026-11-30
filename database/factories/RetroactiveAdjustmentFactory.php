<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\RetroactiveAdjustment;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<RetroactiveAdjustment> */
class RetroactiveAdjustmentFactory extends Factory
{
    protected $model = RetroactiveAdjustment::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'employee_id' => Employee::factory(),
            'original_period_id' => PayrollPeriod::factory()->closed(),
            'target_open_period_id' => null,
            'source_type' => 'manual',
            'source_id' => null,
            'amount' => 50,
            'direction' => 'addition',
            'currency' => 'USD',
            'explanation' => 'Approved correction to a closed period.',
            'status' => 'pending',
            'created_by_user_id' => 1,
            'applied_at' => null,
        ];
    }

    public function assigned(PayrollPeriod $target): static
    {
        return $this->state(fn () => ['status' => 'assigned', 'target_open_period_id' => $target->id]);
    }
}
