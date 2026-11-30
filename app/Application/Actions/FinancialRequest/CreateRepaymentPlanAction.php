<?php

namespace App\Application\Actions\FinancialRequest;

use App\Domain\FinancialRequest\Enums\FinancialRequestStatus;
use App\Domain\FinancialRequest\Enums\RepaymentInstallmentStatus;
use App\Domain\FinancialRequest\Enums\RepaymentPlanStatus;
use App\Domain\FinancialRequest\Exceptions\FinancialRequestException;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\FinancialRequest\Models\Liability;
use App\Domain\FinancialRequest\Models\RepaymentInstallment;
use App\Domain\FinancialRequest\Models\RepaymentPlan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * docs/WORKFLOWS.md §12 "Create Repayment Schedule". No installment
 * cadence is documented anywhere; a monthly cadence from
 * `first_installment_date` is the narrowest technical default (ADR-34),
 * matching Payroll's own monthly period convention (Phase 9).
 */
class CreateRepaymentPlanAction
{
    /** @throws FinancialRequestException */
    public function execute(FinancialRequest $request): RepaymentPlan
    {
        return DB::transaction(function () use ($request) {
            /** @var FinancialRequest $locked */
            $locked = FinancialRequest::forCompany($request->company_id)->lockForUpdate()->findOrFail($request->id);

            $current = $locked->status instanceof FinancialRequestStatus ? $locked->status : FinancialRequestStatus::from($locked->status);

            if (! $current->canTransitionTo(FinancialRequestStatus::Repayment)) {
                throw FinancialRequestException::invalidTransition($current->value, FinancialRequestStatus::Repayment->value);
            }

            $liability = Liability::forCompany($locked->company_id)
                ->where('source_type', Liability::SOURCE_FINANCIAL_REQUEST)
                ->where('source_id', $locked->id)
                ->firstOrFail();

            $plan = RepaymentPlan::create([
                'company_id' => $locked->company_id,
                'employee_id' => $locked->employee_id,
                'financial_request_id' => $locked->id,
                'liability_id' => $liability->id,
                'first_installment_date' => $locked->first_installment_date,
                'installment_count' => $locked->installments_count,
                'installment_amount' => $locked->installment_amount,
                'currency' => $locked->currency,
                'status' => RepaymentPlanStatus::Active,
                'started_at' => now(),
            ]);

            $firstDate = Carbon::parse($locked->first_installment_date);
            for ($i = 1; $i <= $locked->installments_count; $i++) {
                RepaymentInstallment::create([
                    'company_id' => $locked->company_id,
                    'repayment_plan_id' => $plan->id,
                    'sequence' => $i,
                    'due_date' => $firstDate->copy()->addMonthsNoOverflow($i - 1)->toDateString(),
                    'expected_amount' => $locked->installment_amount,
                    'paid_amount' => 0,
                    'currency' => $locked->currency,
                    'status' => RepaymentInstallmentStatus::Pending,
                ]);
            }

            $locked->forceFill(['status' => FinancialRequestStatus::Repayment])->save();

            return $plan->fresh();
        });
    }
}
