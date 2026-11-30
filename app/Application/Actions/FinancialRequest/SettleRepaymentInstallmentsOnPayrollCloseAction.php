<?php

namespace App\Application\Actions\FinancialRequest;

use App\Domain\FinancialRequest\Enums\FinancialRequestStatus;
use App\Domain\FinancialRequest\Enums\LiabilityStatus;
use App\Domain\FinancialRequest\Enums\RepaymentInstallmentStatus;
use App\Domain\FinancialRequest\Enums\RepaymentPlanStatus;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\FinancialRequest\Models\Liability;
use App\Domain\FinancialRequest\Models\RepaymentInstallment;
use App\Domain\FinancialRequest\Models\RepaymentPlan;
use App\Domain\Payroll\Enums\PayrollLineSourceType;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\PayrollLine;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Support\Money;
use Illuminate\Support\Collection;

/**
 * docs/WORKFLOWS.md §12 "Update Remaining Balance -> Close". Called from
 * ClosePayrollPeriodAction (ADR-34), inside the same transaction: only
 * when a period is actually CLOSED does a `loan_repayment` payroll line
 * become a real payment — while the period is still open/in_review, the
 * line is only a preview (regenerated every recalculation, never
 * touches the installment/liability). The closed payroll itself is
 * never mutated again by this or any later step.
 */
class SettleRepaymentInstallmentsOnPayrollCloseAction
{
    public function execute(PayrollPeriod $period, Collection $recordIds): void
    {
        $lines = PayrollLine::forCompany($period->company_id)
            ->whereIn('payroll_employee_record_id', $recordIds)
            ->where('source_type', PayrollLineSourceType::LOAN_REPAYMENT)
            ->get();

        foreach ($lines as $line) {
            $installment = RepaymentInstallment::forCompany($period->company_id)->find($line->source_id);
            if ($installment === null) {
                continue;
            }

            // The installment and liability are denominated in the original
            // request currency. Payroll-line conversion is only for the net
            // salary total; never write that converted amount back to a loan.
            if ($line->currency !== $installment->currency) {
                throw new \LogicException('Payroll loan deduction currency does not match its repayment installment.');
            }

            $record = PayrollEmployeeRecord::forCompany($period->company_id)->find($line->payroll_employee_record_id);
            $plan = RepaymentPlan::forCompany($period->company_id)->find($installment->repayment_plan_id);
            if ($record === null || $plan === null || (int) $record->employee_id !== (int) $plan->employee_id) {
                throw new \LogicException('Payroll loan deduction is not linked to the installment employee.');
            }

            // A partially paid installment can appear in a later payroll.
            // Only skip a line already settled in this period, not one paid
            // by an earlier payroll.
            if ((int) $installment->payroll_period_id === (int) $period->id
                || (int) $installment->payroll_line_id === (int) $line->id) {
                continue;
            }

            $paymentAmount = (string) $line->amount;
            $paid = Money::add((string) $installment->paid_amount, $paymentAmount);
            $isFullyPaid = Money::compare($paid, (string) $installment->expected_amount) >= 0;

            $installment->forceFill([
                'paid_amount' => Money::round($paid),
                'payroll_period_id' => $period->id,
                'payroll_line_id' => $line->id,
                'status' => $isFullyPaid ? RepaymentInstallmentStatus::Paid : RepaymentInstallmentStatus::PartiallyPaid,
                'paid_at' => $isFullyPaid ? now() : null,
            ])->save();

            $this->settleLiability($period, $installment, $paymentAmount);
        }
    }

    private function settleLiability(PayrollPeriod $period, RepaymentInstallment $installment, string $paidThisInstallment): void
    {
        /** @var RepaymentPlan $plan */
        $plan = RepaymentPlan::forCompany($period->company_id)->find($installment->repayment_plan_id);
        if ($plan === null) {
            return;
        }

        $liability = Liability::forCompany($period->company_id)->find($plan->liability_id);
        if ($liability === null) {
            return;
        }

        if ($liability->currency !== $installment->currency) {
            throw new \LogicException('Repayment installment currency does not match its financial liability.');
        }

        $liabilityPaid = Money::round(Money::add((string) $liability->paid_amount, $paidThisInstallment));
        $liabilityRemaining = Money::round(Money::sub((string) $liability->original_amount, $liabilityPaid));
        $liabilityClosed = Money::compare($liabilityRemaining, 0) <= 0;

        $liability->forceFill([
            'paid_amount' => $liabilityPaid,
            'remaining_amount' => $liabilityClosed ? '0.00' : $liabilityRemaining,
            'status' => $liabilityClosed ? LiabilityStatus::Closed : LiabilityStatus::PartiallyPaid,
            'closed_at' => $liabilityClosed ? now() : null,
        ])->save();

        $allInstallmentsPaid = ! RepaymentInstallment::forCompany($period->company_id)
            ->where('repayment_plan_id', $plan->id)
            ->whereNotIn('status', [RepaymentInstallmentStatus::Paid->value, RepaymentInstallmentStatus::Cancelled->value])
            ->exists();

        if ($allInstallmentsPaid) {
            $plan->forceFill(['status' => RepaymentPlanStatus::Completed])->save();
        }

        $request = FinancialRequest::forCompany($period->company_id)->find($plan->financial_request_id);
        if ($request === null) {
            return;
        }

        $currentStatus = $request->status instanceof FinancialRequestStatus ? $request->status : FinancialRequestStatus::from($request->status);
        $targetStatus = $allInstallmentsPaid ? FinancialRequestStatus::FullyPaid : FinancialRequestStatus::PartiallyPaid;

        if ($currentStatus->canTransitionTo($targetStatus)) {
            $request->forceFill(['status' => $targetStatus])->save();
        }
    }
}
