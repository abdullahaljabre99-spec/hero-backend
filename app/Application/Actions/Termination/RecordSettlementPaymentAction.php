<?php

namespace App\Application\Actions\Termination;

use App\Domain\Termination\Enums\FinalSettlementStatus;
use App\Domain\Termination\Exceptions\TerminationException;
use App\Domain\Termination\Models\FinalSettlement;
use App\Domain\Termination\Models\TerminationCase;
use App\Domain\Termination\Services\TerminationBlockerService;
use App\Domain\Termination\Services\TerminationHistory;
use Illuminate\Support\Facades\DB;

/**
 * approved -> paid. Records that the payment was made and its reference (HERO does not move money).
 * Blocking conditions are evaluated first; a block is recorded in the history and refused. Idempotent:
 * once paid, a second call is an invalid transition, never a second payment.
 */
class RecordSettlementPaymentAction
{
    public function __construct(
        private readonly TerminationHistory $history,
        private readonly TerminationBlockerService $blockers,
    ) {}

    /**
     * @throws TerminationException
     */
    public function execute(FinalSettlement $settlement, string $paymentReference, int $userId): FinalSettlement
    {
        $paymentReference = trim($paymentReference);
        if ($paymentReference === '') {
            throw TerminationException::paymentReferenceRequired();
        }

        $case = TerminationCase::withoutGlobalScopes()->where('company_id', $settlement->company_id)->findOrFail($settlement->termination_case_id);

        if ($settlement->status === FinalSettlementStatus::Approved) {
            $blockers = $this->blockers->evaluate($case, TerminationBlockerService::STAGE_PAYMENT);
            if ($blockers !== []) {
                DB::transaction(function () use ($case, $settlement, $userId, $blockers) {
                    $this->history->record($case, 'settlement_payment_blocked', $userId, null, null,
                        implode(' ', array_map(fn ($b) => $b['message'], $blockers)), 'final_settlement', $settlement->id);
                });
                $this->history->notify('settlement.blocked', $case, $settlement->id, $userId);
                throw TerminationException::blocked($blockers);
            }
        }

        return DB::transaction(function () use ($settlement, $paymentReference, $userId) {
            $lockedCase = TerminationCase::withoutGlobalScopes()->where('company_id', $settlement->company_id)->lockForUpdate()->findOrFail($settlement->termination_case_id);
            $locked = FinalSettlement::withoutGlobalScopes()->where('company_id', $settlement->company_id)->lockForUpdate()->findOrFail($settlement->id);

            if (! $locked->status->canTransitionTo(FinalSettlementStatus::Paid)) {
                throw TerminationException::invalidTransition($locked->status->value, FinalSettlementStatus::Paid->value, 'final settlement');
            }

            $this->history->syncManager($lockedCase, $userId);

            $locked->update([
                'status' => FinalSettlementStatus::Paid,
                'payment_reference' => $paymentReference,
                'paid_by_user_id' => $userId,
                'paid_at' => now(),
            ]);

            $this->history->record($lockedCase, 'settlement_paid', $userId, FinalSettlementStatus::Approved->value, FinalSettlementStatus::Paid->value,
                sprintf('Payment reference: %s; payable %s %s.', $paymentReference, $locked->payable_amount, $locked->currency), 'final_settlement', $locked->id);
            $this->history->notify('settlement.paid', $lockedCase, $locked->id, $userId);

            return $locked->fresh();
        });
    }
}
