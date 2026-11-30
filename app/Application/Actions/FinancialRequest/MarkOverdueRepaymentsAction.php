<?php

namespace App\Application\Actions\FinancialRequest;

use App\Domain\FinancialRequest\Enums\FinancialRequestStatus;
use App\Domain\FinancialRequest\Enums\LiabilityStatus;
use App\Domain\FinancialRequest\Enums\RepaymentInstallmentStatus;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\FinancialRequest\Models\Liability;
use App\Domain\FinancialRequest\Models\RepaymentInstallment;
use App\Domain\FinancialRequest\Models\RepaymentPlan;
use Illuminate\Support\Facades\DB;

/**
 * docs/WORKFLOWS.md §12 "overdue" state. No scheduler/cron precedent
 * exists anywhere in this codebase (checked: app/Console has no
 * commands), so this is a plain, explicitly-invoked action rather than
 * an invented Kernel schedule — see ADR-34 "known limitation": wiring it
 * to run automatically is deferred to whichever future phase introduces
 * scheduled jobs.
 */
class MarkOverdueRepaymentsAction
{
    public function execute(int $companyId): int
    {
        return DB::transaction(function () use ($companyId) {
            $overdueInstallments = RepaymentInstallment::forCompany($companyId)
                ->whereIn('status', [RepaymentInstallmentStatus::Pending->value, RepaymentInstallmentStatus::PartiallyPaid->value])
                ->where('due_date', '<', now()->toDateString())
                ->get();

            $planIds = [];

            foreach ($overdueInstallments as $installment) {
                $installment->update(['status' => RepaymentInstallmentStatus::Overdue]);
                $planIds[$installment->repayment_plan_id] = true;
            }

            foreach (array_keys($planIds) as $planId) {
                $plan = RepaymentPlan::forCompany($companyId)->find($planId);
                if ($plan === null) {
                    continue;
                }

                Liability::forCompany($companyId)->whereKey($plan->liability_id)
                    ->whereIn('status', [LiabilityStatus::Active->value, LiabilityStatus::PartiallyPaid->value])
                    ->update(['status' => LiabilityStatus::Overdue->value]);

                $request = FinancialRequest::forCompany($companyId)->find($plan->financial_request_id);
                if ($request === null) {
                    continue;
                }
                $current = $request->status instanceof FinancialRequestStatus ? $request->status : FinancialRequestStatus::from($request->status);
                if ($current->canTransitionTo(FinancialRequestStatus::Overdue)) {
                    $request->forceFill(['status' => FinancialRequestStatus::Overdue])->save();
                }
            }

            return $overdueInstallments->count();
        });
    }
}
