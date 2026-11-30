<?php

namespace App\Application\Actions\Payroll;

use App\Domain\Payroll\Exceptions\PayrollValidationException;
use App\Domain\Payroll\Models\PayrollComponent;
use Illuminate\Support\Facades\DB;

class UpdatePayrollComponentAction
{
    /**
     * @throws PayrollValidationException
     */
    public function execute(PayrollComponent $component, array $data): PayrollComponent
    {
        $amountType = $data['amount_type'] ?? $component->amount_type->value;

        $fixedAmount = $data['fixed_amount'] ?? $component->fixed_amount;
        if ($amountType === 'fixed' && ($fixedAmount === null || $fixedAmount === '' || (float) $fixedAmount < 0)) {
            throw PayrollValidationException::invalidComponentAmount();
        }

        if ($amountType === 'percentage' && ! isset($data['percentage_value']) && $component->percentage_value === null) {
            throw PayrollValidationException::invalidComponentAmount();
        }

        if (isset($data['code']) && $data['code'] !== $component->code) {
            $exists = PayrollComponent::forCompany($component->company_id)
                ->where('code', $data['code'])
                ->where('id', '!=', $component->id)
                ->exists();

            if ($exists) {
                throw PayrollValidationException::componentCodeAlreadyExists();
            }
        }

        DB::transaction(fn () => $component->update($data));

        return $component->fresh();
    }
}
