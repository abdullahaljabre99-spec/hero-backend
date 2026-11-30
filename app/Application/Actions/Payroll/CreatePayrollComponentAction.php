<?php

namespace App\Application\Actions\Payroll;

use App\Domain\Payroll\Exceptions\PayrollValidationException;
use App\Domain\Payroll\Models\PayrollComponent;
use Illuminate\Support\Facades\DB;

/**
 * docs/DATABASE.md §24 "payroll_components" — company-configurable.
 */
class CreatePayrollComponentAction
{
    /**
     * @throws PayrollValidationException
     */
    public function execute(int $companyId, array $data): PayrollComponent
    {
        $this->assertValidAmount($data);

        if (PayrollComponent::forCompany($companyId)->where('code', $data['code'])->exists()) {
            throw PayrollValidationException::componentCodeAlreadyExists();
        }

        return DB::transaction(fn () => PayrollComponent::create(array_merge($data, [
            'company_id' => $companyId,
            'status' => $data['status'] ?? 'active',
        ])));
    }

    private function assertValidAmount(array $data): void
    {
        $amountType = $data['amount_type'] ?? null;

        if ($amountType === 'fixed' && (! isset($data['fixed_amount']) || $data['fixed_amount'] === '' || (float) $data['fixed_amount'] < 0)) {
            throw PayrollValidationException::invalidComponentAmount();
        }

        if ($amountType === 'percentage' && ! isset($data['percentage_value'])) {
            throw PayrollValidationException::invalidComponentAmount();
        }
    }
}
