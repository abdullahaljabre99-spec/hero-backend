<?php

namespace App\Application\Actions\Payroll;

use App\Domain\Payroll\Enums\PayrollPeriodStatus;
use App\Domain\Payroll\Exceptions\PayrollTransitionException;
use App\Domain\Payroll\Exceptions\PayrollValidationException;
use App\Domain\Payroll\Models\PayrollPeriod;
use Illuminate\Support\Facades\DB;

/**
 * docs/DATABASE.md §25 status machine: open -> in_review.
 */
class SubmitPayrollPeriodForReviewAction
{
    /**
     * @throws PayrollTransitionException
     * @throws PayrollValidationException
     */
    public function execute(PayrollPeriod $period, int $submittedByUserId): PayrollPeriod
    {
        return DB::transaction(function () use ($period, $submittedByUserId) {
            $period = PayrollPeriod::forCompany($period->company_id)->lockForUpdate()->findOrFail($period->id);

            $current = $period->status instanceof PayrollPeriodStatus ? $period->status : PayrollPeriodStatus::from($period->status);

            if (! $current->canTransitionTo(PayrollPeriodStatus::InReview)) {
                throw new PayrollTransitionException($current->value, PayrollPeriodStatus::InReview->value);
            }

            if (! $period->employeeRecords()->where('status', '!=', 'pending')->exists()) {
                throw PayrollValidationException::calculationNotYetRun();
            }

            $period->forceFill([
                'status' => PayrollPeriodStatus::InReview,
                'submitted_by_user_id' => $submittedByUserId,
                'submitted_at' => now(),
            ])->save();

            return $period->fresh();
        });
    }
}
