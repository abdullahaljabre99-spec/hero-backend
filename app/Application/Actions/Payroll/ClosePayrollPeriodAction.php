<?php

namespace App\Application\Actions\Payroll;

use App\Application\Actions\FinancialRequest\SettleRepaymentInstallmentsOnPayrollCloseAction;
use App\Domain\Overtime\Enums\OvertimeResultStatus;
use App\Domain\Overtime\Models\OvertimeResult;
use App\Domain\Payroll\Enums\PayrollLineSourceType;
use App\Domain\Payroll\Enums\PayrollPeriodStatus;
use App\Domain\Payroll\Exceptions\PayrollTransitionException;
use App\Domain\Payroll\Models\PayrollLine;
use App\Domain\Payroll\Models\PayrollPeriod;
use Illuminate\Support\Facades\DB;

/**
 * docs/MODULES.md §20 "Payroll lock module": closing is the absolute
 * lock — after this, no normal edit/delete/reopen/recalculate.
 */
class ClosePayrollPeriodAction
{
    public function __construct(
        private readonly SettleRepaymentInstallmentsOnPayrollCloseAction $settleRepayments,
    ) {}

    /**
     * @throws PayrollTransitionException
     */
    public function execute(PayrollPeriod $period, int $closedByUserId): PayrollPeriod
    {
        return DB::transaction(function () use ($period, $closedByUserId) {
            $period = PayrollPeriod::forCompany($period->company_id)->lockForUpdate()->findOrFail($period->id);

            $current = $period->status instanceof PayrollPeriodStatus ? $period->status : PayrollPeriodStatus::from($period->status);

            if (! $current->canTransitionTo(PayrollPeriodStatus::Closed)) {
                throw new PayrollTransitionException($current->value, PayrollPeriodStatus::Closed->value);
            }

            $period->forceFill([
                'status' => PayrollPeriodStatus::Closed,
                'closed_by_user_id' => $closedByUserId,
                'closed_at' => now(),
            ])->save();

            $recordIds = $period->employeeRecords()->pluck('id');

            $overtimeResultIds = PayrollLine::forCompany($period->company_id)
                ->whereIn('payroll_employee_record_id', $recordIds)
                ->where('source_type', PayrollLineSourceType::OVERTIME)
                ->pluck('source_id')
                ->filter()
                ->unique();

            if ($overtimeResultIds->isNotEmpty()) {
                OvertimeResult::forCompany($period->company_id)
                    ->whereIn('id', $overtimeResultIds)
                    ->where('status', OvertimeResultStatus::Paid->value)
                    ->update(['status' => OvertimeResultStatus::Closed->value]);
            }

            // Phase 11 (ADR-34): finalize loan repayment deductions into
            // the installment/liability/plan/request records.
            $this->settleRepayments->execute($period, $recordIds);

            return $period->fresh();
        });
    }
}
