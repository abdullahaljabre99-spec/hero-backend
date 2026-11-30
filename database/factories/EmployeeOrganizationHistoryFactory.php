<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Employee\Models\EmployeeOrganizationHistory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeOrganizationHistory>
 */
class EmployeeOrganizationHistoryFactory extends Factory
{
    protected $model = EmployeeOrganizationHistory::class;

    public function definition(): array
    {
        $company = Company::factory()->create();

        return [
            'company_id' => $company->id,
            'employee_id' => Employee::factory()->create(['company_id' => $company->id])->id,
            'effective_date' => $this->faker->dateTimeBetween('-1 year', 'now')->format('Y-m-d'),
            'reason' => $this->faker->sentence(),
        ];
    }

    /**
     * Convenience state to keep company_id/employee_id consistent, since
     * the two independent factory() calls in definition() above would
     * otherwise create two unrelated companies. Tests should generally
     * use this state (`for($employee)`-style is not sufficient alone,
     * since company_id must also be set explicitly).
     */
    public function forEmployee(Employee $employee): static
    {
        return $this->state(fn () => [
            'company_id' => $employee->company_id,
            'employee_id' => $employee->id,
        ]);
    }
}
