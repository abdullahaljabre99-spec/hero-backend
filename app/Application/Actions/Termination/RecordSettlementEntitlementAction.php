<?php

namespace App\Application\Actions\Termination;

use App\Application\Services\Audit\AuditLogger;
use App\Domain\Termination\Enums\FinalSettlementStatus;
use App\Domain\Termination\Exceptions\TerminationException;
use App\Domain\Termination\Models\FinalSettlement;
use App\Domain\Termination\Models\SettlementEntitlementDecision;
use App\Domain\Termination\Models\TerminationCase;
use App\Domain\Termination\Services\SettlementEntitlementService;
use App\Domain\Termination\Services\TerminationHistory;
use Illuminate\Support\Facades\DB;

/** Records (or replaces) the decision for one mandatory entitlement while the settlement is still open for edits. */
class RecordSettlementEntitlementAction
{
    public function __construct(
        private readonly SettlementEntitlementService $entitlements,
        private readonly TerminationHistory $history,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws TerminationException */
    public function execute(TerminationCase $case, string $code, string $outcome, ?string $reason, int $userId): SettlementEntitlementDecision
    {
        return DB::transaction(function () use ($case, $code, $outcome, $reason, $userId) {
            $settlement = FinalSettlement::withoutGlobalScopes()->where('company_id', $case->company_id)
                ->where('termination_case_id', $case->id)->lockForUpdate()->first();

            if ($settlement === null) {
                throw new TerminationException('This termination has no calculated settlement yet.', 'settlement_missing', 409);
            }

            if (! in_array($settlement->status, [FinalSettlementStatus::Calculated, FinalSettlementStatus::HrReview], true)) {
                throw new TerminationException("Entitlement decisions can only be changed while the settlement is calculated or in HR review (now: {$settlement->status->value}).", 'settlement_locked', 409);
            }

            if (! in_array($code, $this->entitlements->requiredCodes($case->company_id), true)) {
                throw new TerminationException("[{$code}] is not a mandatory entitlement for this company.", 'entitlement_unknown', 422);
            }

            if ($outcome === SettlementEntitlementDecision::OUTCOME_NOT_APPLICABLE && mb_strlen(trim((string) $reason)) < 10) {
                throw new TerminationException('Marking an entitlement not applicable requires a reason of at least 10 characters.', 'entitlement_reason_required', 422);
            }

            if ($outcome === SettlementEntitlementDecision::OUTCOME_INCLUDED && ! $this->entitlements->supported($settlement, $code, $outcome)) {
                throw new TerminationException("Add a manual settlement line with entitlement_code [{$code}] (and its reason) in the calculation before marking it included.", 'entitlement_line_missing', 422);
            }

            $before = SettlementEntitlementDecision::withoutGlobalScopes()->where('final_settlement_id', $settlement->id)->where('code', $code)->first();

            $decision = SettlementEntitlementDecision::withoutGlobalScopes()->updateOrCreate(
                ['final_settlement_id' => $settlement->id, 'code' => $code],
                ['company_id' => $case->company_id, 'outcome' => $outcome, 'reason' => $reason, 'decided_by_user_id' => $userId, 'decided_at' => now()],
            );

            $this->history->record($case, 'settlement_entitlement_decided', $userId, $before?->outcome, $outcome,
                "Entitlement [{$code}]: {$outcome}".($reason ? " — {$reason}" : ''), 'final_settlement', $settlement->id);
            $this->audit->record('termination.settlement_entitlement_decided', 'final_settlement', $settlement->id, $case->company_id,
                $before ? ['code' => $code, 'outcome' => $before->outcome] : null, ['code' => $code, 'outcome' => $outcome]);

            return $decision;
        });
    }
}
