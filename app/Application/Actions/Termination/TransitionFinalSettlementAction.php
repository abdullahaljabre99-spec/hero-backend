<?php

namespace App\Application\Actions\Termination;

use App\Domain\Termination\Enums\FinalSettlementStatus;
use App\Domain\Termination\Enums\TerminationCaseStatus;
use App\Domain\Termination\Exceptions\TerminationException;
use App\Domain\Termination\Models\FinalSettlement;
use App\Domain\Termination\Models\TerminationCase;
use App\Domain\Termination\Services\SettlementEntitlementService;
use App\Domain\Termination\Services\TerminationHistory;
use Illuminate\Support\Facades\DB;

/**
 * Review / approval state machine of the settlement: calculated -> hr_review -> finance_review ->
 * management_review -> approved, with return-for-recalculation and rejection. Payment and closure are NOT
 * transitions here (RecordSettlementPaymentAction / CloseTerminationAction). The settlement is re-read
 * under a lock, so concurrent or repeated calls cannot both succeed; reviewer identity is recorded per step.
 */
class TransitionFinalSettlementAction
{
    public function __construct(
        private readonly TerminationHistory $history,
        private readonly SettlementEntitlementService $entitlements,
    ) {}

    /**
     * @throws TerminationException
     */
    public function execute(FinalSettlement $settlement, FinalSettlementStatus $target, int $userId, ?string $reason = null): FinalSettlement
    {
        if (in_array($target, [FinalSettlementStatus::Paid, FinalSettlementStatus::Closed, FinalSettlementStatus::Cancelled], true)) {
            throw TerminationException::invalidTransition($settlement->status->value, $target->value, 'final settlement');
        }

        return DB::transaction(function () use ($settlement, $target, $userId, $reason) {
            $case = TerminationCase::withoutGlobalScopes()->where('company_id', $settlement->company_id)->lockForUpdate()->findOrFail($settlement->termination_case_id);
            $locked = FinalSettlement::withoutGlobalScopes()->where('company_id', $settlement->company_id)->lockForUpdate()->findOrFail($settlement->id);

            $current = $locked->status;
            if (! $current->canTransitionTo($target)) {
                throw TerminationException::invalidTransition($current->value, $target->value, 'final settlement');
            }

            if ($case->status->isTerminal()) {
                throw TerminationException::caseClosed();
            }

            $this->history->syncManager($case, $userId);

            // Mandatory entitlements (company list) must have a recorded, supported decision before the
            // settlement can be reviewed or approved: an undecided item is never read as zero.
            if (in_array($target, [FinalSettlementStatus::HrReview, FinalSettlementStatus::Approved], true)) {
                $entitlementBlockers = $this->entitlements->blockers($locked);
                if ($entitlementBlockers !== []) {
                    throw new TerminationException(
                        'Mandatory settlement entitlements are unresolved: '.implode(' ', array_map(fn ($b) => $b['message'], $entitlementBlockers)),
                        'entitlements_unresolved', 422, $entitlementBlockers,
                    );
                }
            }

            $attributes = ['status' => $target];
            switch ($current) {
                case FinalSettlementStatus::HrReview:
                    if ($target === FinalSettlementStatus::FinanceReview) {
                        $attributes += ['hr_reviewed_by_user_id' => $userId, 'hr_reviewed_at' => now()];
                    }
                    break;
                case FinalSettlementStatus::FinanceReview:
                    if ($target === FinalSettlementStatus::ManagementReview) {
                        $attributes += ['finance_reviewed_by_user_id' => $userId, 'finance_reviewed_at' => now()];
                    }
                    break;
                default:
                    break;
            }

            if ($target === FinalSettlementStatus::Approved) {
                $attributes += ['approved_by_user_id' => $userId, 'approved_at' => now()];
            }

            if (in_array($target, [FinalSettlementStatus::Rejected, FinalSettlementStatus::Calculated], true)) {
                $attributes['decision_reason'] = $reason;
            }

            $locked->update($attributes);

            // A rejected settlement ends the whole case; it is never silently reopened.
            if ($target === FinalSettlementStatus::Rejected) {
                $case->update([
                    'status' => TerminationCaseStatus::Rejected,
                    'rejected_by_user_id' => $userId, 'rejected_at' => now(), 'rejection_reason' => $reason, 'open_employee_key' => null,
                ]);
                $this->history->record($case, 'status_changed', $userId, TerminationCaseStatus::Settlement->value, TerminationCaseStatus::Rejected->value, $reason);
            }

            $this->history->record($case, 'settlement_'.$target->value, $userId, $current->value, $target->value, $reason, 'final_settlement', $locked->id);

            if (in_array($target, [FinalSettlementStatus::HrReview, FinalSettlementStatus::FinanceReview, FinalSettlementStatus::ManagementReview], true)) {
                $this->history->notify('settlement.ready_for_review', $case, $locked->id, $userId);
            }
            if ($target === FinalSettlementStatus::Approved) {
                $this->history->notify('settlement.approved', $case, $locked->id, $userId);
            }

            return $locked->fresh();
        });
    }
}
