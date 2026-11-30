<?php

namespace App\Application\Actions\FinancialRequest;

use App\Domain\FinancialRequest\Enums\RepaymentPlanStatus;
use App\Domain\FinancialRequest\Exceptions\FinancialRequestException;
use App\Domain\FinancialRequest\Models\RepaymentInstallment;
use App\Domain\FinancialRequest\Models\RepaymentPlan;
use App\Domain\FinancialRequest\Models\RepaymentPlanAdjustment;
use App\Domain\Payroll\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * docs/DATABASE.md §33 CRITICAL RULE. The ONLY path that may change a
 * plan's schedule once repayment has started (ADR-33): records a
 * repayment_plan_adjustments row with a full before/after snapshot
 * first, then re-schedules/re-prices only the still-unpaid installments
 * — already-paid installments and their history are never touched.
 */
class AdjustRepaymentPlanAction
{
    /** @throws FinancialRequestException */
    public function reschedule(RepaymentPlan $plan, string $newFirstDateForRemaining, string $reason, int $userId): RepaymentPlan
    {
        return $this->apply($plan, RepaymentPlanAdjustment::TYPE_RESCHEDULE, $reason, $userId, function ($unpaid) use ($newFirstDateForRemaining) {
            $start = Carbon::parse($newFirstDateForRemaining);
            foreach ($unpaid as $i => $installment) {
                $installment->update(['due_date' => $start->copy()->addMonthsNoOverflow($i)->toDateString()]);
            }

            return ['first_installment_date' => $unpaid->first()->due_date->toDateString()];
        });
    }

    /** @throws FinancialRequestException */
    public function changeAmount(RepaymentPlan $plan, string $newInstallmentAmount, string $reason, int $userId): RepaymentPlan
    {
        if (Money::compare($newInstallmentAmount, 0) <= 0) {
            throw FinancialRequestException::invalidInstallmentPlan();
        }

        return $this->apply($plan, RepaymentPlanAdjustment::TYPE_AMOUNT_CHANGE, $reason, $userId, function ($unpaid) use ($newInstallmentAmount) {
            foreach ($unpaid as $installment) {
                $installment->update(['expected_amount' => Money::round($newInstallmentAmount)]);
            }

            return ['installment_amount' => Money::round($newInstallmentAmount)];
        });
    }

    /** @throws FinancialRequestException */
    private function apply(RepaymentPlan $plan, string $type, string $reason, int $userId, callable $mutateUnpaid): RepaymentPlan
    {
        return DB::transaction(function () use ($plan, $type, $reason, $userId, $mutateUnpaid) {
            /** @var RepaymentPlan $locked */
            $locked = RepaymentPlan::forCompany($plan->company_id)->lockForUpdate()->findOrFail($plan->id);

            if ($locked->status !== RepaymentPlanStatus::Active) {
                throw FinancialRequestException::repaymentPlanNotActive();
            }

            $unpaid = RepaymentInstallment::forCompany($locked->company_id)
                ->where('repayment_plan_id', $locked->id)
                ->whereIn('status', ['pending', 'overdue', 'partially_paid'])
                ->orderBy('sequence')
                ->lockForUpdate()
                ->get();

            if ($unpaid->isEmpty()) {
                throw FinancialRequestException::noEligibleInstallments();
            }

            $previousState = [
                'first_installment_date' => $locked->first_installment_date->toDateString(),
                'installment_count' => $locked->installment_count,
                'installment_amount' => (string) $locked->installment_amount,
                'unpaid_installments' => $unpaid->map(fn ($i) => [
                    'id' => $i->id, 'sequence' => $i->sequence,
                    'due_date' => $i->due_date->toDateString(), 'expected_amount' => (string) $i->expected_amount,
                ])->all(),
            ];

            $newFields = $mutateUnpaid($unpaid);
            $locked->forceFill($newFields)->save();

            RepaymentPlanAdjustment::create([
                'company_id' => $locked->company_id,
                'repayment_plan_id' => $locked->id,
                'adjustment_type' => $type,
                'reason' => $reason,
                'previous_state' => $previousState,
                'new_state' => array_merge($newFields, [
                    'unpaid_installments' => $unpaid->fresh()->map(fn ($i) => [
                        'id' => $i->id, 'sequence' => $i->sequence,
                        'due_date' => $i->due_date->toDateString(), 'expected_amount' => (string) $i->expected_amount,
                    ])->all(),
                ]),
                'created_by_user_id' => $userId,
            ]);

            return $locked->fresh();
        });
    }
}
