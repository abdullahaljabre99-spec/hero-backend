<?php

namespace App\Application\Actions\Payroll;

use App\Domain\Overtime\Enums\OvertimeResultStatus;
use App\Domain\Overtime\Models\OvertimeResult;
use App\Domain\Payroll\Enums\PayrollLineSourceType;
use App\Domain\Payroll\Enums\PayrollPeriodStatus;
use App\Domain\Payroll\Exceptions\PayrollTransitionException;
use App\Domain\Payroll\Exceptions\PayrollValidationException;
use App\Domain\Payroll\Models\PayrollLine;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\PayrollWarning;
use Illuminate\Support\Facades\DB;

/**
 * docs/WORKFLOWS.md §21 "Final approval": "Blocking warnings must
 * prevent completion unless explicitly overridden by an authorized
 * role" (docs/CLAUDE.md "Payroll Warnings"). This phase does not
 * implement a separate "override despite blocking warning" mechanism —
 * no such override data model (who, why, audit) is specified anywhere
 * in the source docs, so approval simply requires every blocking
 * warning to first be resolved (PayrollWarning.resolved = true) or
 * reconfigured as non-blocking, rather than fabricating an unspecified
 * override flow (docs/DECISIONS.md ADR-28).
 *
 * On success (docs/DECISIONS.md ADR-21/ADR-26): every OvertimeResult
 * referenced by an `overtime` payroll_lines row across this period's
 * employee records is marked `paid` — the exact Phase 8/9 handoff this
 * phase exists to complete.
 */
class ApprovePayrollPeriodAction
{
    /**
     * @throws PayrollTransitionException
     * @throws PayrollValidationException
     */
    public function execute(PayrollPeriod $period, int $approvedByUserId): PayrollPeriod
    {
        return DB::transaction(function () use ($period, $approvedByUserId) {
            $period = PayrollPeriod::forCompany($period->company_id)->lockForUpdate()->findOrFail($period->id);

            $current = $period->status instanceof PayrollPeriodStatus ? $period->status : PayrollPeriodStatus::from($period->status);

            if (! $current->canTransitionTo(PayrollPeriodStatus::Approved)) {
                throw new PayrollTransitionException($current->value, PayrollPeriodStatus::Approved->value);
            }

            $recordIds = $period->employeeRecords()->pluck('id');

            $hasBlockingWarnings = PayrollWarning::forCompany($period->company_id)
                ->whereIn('payroll_employee_record_id', $recordIds)
                ->where('blocks_approval', true)
                ->where('resolved', false)
                ->exists();

            if ($hasBlockingWarnings) {
                throw PayrollValidationException::blockingWarningsPresent();
            }

            $period->forceFill([
                'status' => PayrollPeriodStatus::Approved,
                'approved_by_user_id' => $approvedByUserId,
                'approved_at' => now(),
            ])->save();

            $period->employeeRecords()->update(['status' => 'approved']);

            $overtimeResultIds = PayrollLine::forCompany($period->company_id)
                ->whereIn('payroll_employee_record_id', $recordIds)
                ->where('source_type', PayrollLineSourceType::OVERTIME)
                ->pluck('source_id')
                ->filter()
                ->unique();

            if ($overtimeResultIds->isNotEmpty()) {
                OvertimeResult::forCompany($period->company_id)
                    ->whereIn('id', $overtimeResultIds)
                    ->where('status', OvertimeResultStatus::ApprovedForPayroll->value)
                    ->update(['status' => OvertimeResultStatus::Paid->value]);
            }

            return $period->fresh();
        });
    }
}
