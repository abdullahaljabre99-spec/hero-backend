<?php

namespace App\Application\Actions\Termination;

use App\Domain\FinancialRequest\Enums\FinancialRequestStatus;
use App\Domain\FinancialRequest\Enums\LiabilityStatus;
use App\Domain\FinancialRequest\Enums\RepaymentInstallmentStatus;
use App\Domain\FinancialRequest\Enums\RepaymentPlanStatus;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\FinancialRequest\Models\Liability;
use App\Domain\FinancialRequest\Models\RepaymentInstallment;
use App\Domain\FinancialRequest\Models\RepaymentPlan;
use App\Domain\Payroll\Support\Money;
use App\Domain\Termination\Models\FinalSettlement;
use App\Domain\Termination\Models\TerminationCase;
use App\Domain\Termination\Services\TerminationHistory;

/**
 * Keeps the Phase 11 liability register consistent with a paid settlement: a liability netted in the
 * settlement is recovered through it, so it is closed here exactly like a payroll recovery would
 * (same fields/enums as SettleRepaymentInstallmentsOnPayrollCloseAction). Runs inside the close
 * transaction. Only when the settlement fully covers its deductions (no shortfall): when it does not,
 * the source defines no allocation order across deductions, so the register is left untouched and the
 * history says so. A liability that changed after the calculation is skipped, never forced.
 */
class SettleLiabilitiesOnTerminationCloseAction
{
    public function __construct(private readonly TerminationHistory $history) {}

    public function execute(TerminationCase $case, FinalSettlement $settlement, int $userId): void
    {
        $lines = $settlement->currentLines()->where('source_type', 'liability')->get();
        if ($lines->isEmpty()) {
            return;
        }

        if ((float) $settlement->shortfall_amount > 0) {
            $this->history->record($case, 'liabilities_left_open', $userId, null, null,
                'The settlement does not fully cover its deductions; no allocation order is defined, so the liability register was not changed.',
                'final_settlement', $settlement->id);

            return;
        }

        foreach ($lines as $line) {
            $liability = Liability::withoutGlobalScopes()->where('company_id', $case->company_id)->where('employee_id', $case->employee_id)->lockForUpdate()->find($line->source_id);

            $open = $liability !== null
                && in_array($liability->status, [LiabilityStatus::Active, LiabilityStatus::PartiallyPaid, LiabilityStatus::Overdue], true)
                && Money::compare((string) $liability->remaining_amount, (string) $line->source_amount) === 0;

            if (! $open) {
                $this->history->record($case, 'liability_not_settled', $userId, null, null,
                    sprintf('Liability #%d changed after the settlement was calculated and was left as is.', $line->source_id), 'liability', (int) $line->source_id);

                continue;
            }

            $liability->forceFill([
                'paid_amount' => $liability->original_amount,
                'remaining_amount' => '0.00',
                'status' => LiabilityStatus::Closed,
                'closed_at' => now(),
            ])->save();

            $plan = RepaymentPlan::withoutGlobalScopes()->where('company_id', $case->company_id)->where('liability_id', $liability->id)->first();
            if ($plan !== null) {
                RepaymentInstallment::withoutGlobalScopes()->where('company_id', $case->company_id)->where('repayment_plan_id', $plan->id)
                    ->whereIn('status', [RepaymentInstallmentStatus::Pending->value, RepaymentInstallmentStatus::PartiallyPaid->value, RepaymentInstallmentStatus::Overdue->value])
                    ->update(['status' => RepaymentInstallmentStatus::Cancelled->value]);
                $plan->forceFill(['status' => RepaymentPlanStatus::Completed])->save();

                $request = FinancialRequest::withoutGlobalScopes()->where('company_id', $case->company_id)->find($plan->financial_request_id);
                if ($request !== null) {
                    $current = $request->status instanceof FinancialRequestStatus ? $request->status : FinancialRequestStatus::from($request->status);
                    if ($current->canTransitionTo(FinancialRequestStatus::FullyPaid)) {
                        $request->forceFill(['status' => FinancialRequestStatus::FullyPaid])->save();
                    }
                }
            }

            $this->history->record($case, 'liability_settled', $userId, null, null,
                sprintf('Liability #%d (%s %s) recovered through the final settlement.', $liability->id, $line->source_amount, $line->source_currency ?? $liability->currency), 'liability', $liability->id);
        }
    }
}
