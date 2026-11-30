<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\FinancialRequest\Models\FinancialRequestType;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<FinancialRequest> */
class FinancialRequestFactory extends Factory
{
    protected $model = FinancialRequest::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'employee_id' => Employee::factory(),
            'financial_request_type_id' => FinancialRequestType::factory(),
            'amount' => 1200,
            'currency' => 'USD',
            'reason' => 'Personal loan request.',
            'request_date' => now()->toDateString(),
            'installments_count' => 12,
            'installment_amount' => 100,
            'first_installment_date' => now()->addMonth()->toDateString(),
            'status' => 'draft',
            'requested_by_user_id' => 1,
        ];
    }
}
