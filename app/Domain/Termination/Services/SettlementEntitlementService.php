<?php

namespace App\Domain\Termination\Services;

use App\Domain\Termination\Models\FinalSettlement;
use App\Domain\Termination\Models\FinalSettlementLine;
use App\Domain\Termination\Models\SettlementEntitlementDecision;

/**
 * Fail-closed bookkeeping for mandatory entitlements. "Not decided" and "decided but unsupported" are
 * both blockers; nothing here ever substitutes zero for an undecided item.
 */
class SettlementEntitlementService
{
    public function __construct(private readonly TerminationSettingService $settings) {}

    /** @return list<string> */
    public function requiredCodes(int $companyId): array
    {
        $configured = $this->settings->forCompany($companyId)->required_entitlements;

        return array_values(array_unique(is_array($configured) ? $configured : (array) config('termination_settlement.default_required_entitlements', [])));
    }

    /** @return list<array{code: string, state: string, outcome: ?string, reason: ?string, decided_by_user_id: ?int, decided_at: ?string}> */
    public function states(FinalSettlement $settlement): array
    {
        $decisions = SettlementEntitlementDecision::withoutGlobalScopes()
            ->where('company_id', $settlement->company_id)->where('final_settlement_id', $settlement->id)->get()->keyBy('code');

        return array_map(function (string $code) use ($decisions, $settlement) {
            $d = $decisions->get($code);

            return [
                'code' => $code,
                'state' => $d === null ? 'undecided' : ($this->supported($settlement, $code, $d->outcome) ? 'decided' : 'unsupported'),
                'outcome' => $d?->outcome,
                'reason' => $d?->reason,
                'decided_by_user_id' => $d?->decided_by_user_id,
                'decided_at' => $d?->decided_at?->toIso8601String(),
            ];
        }, $this->requiredCodes($settlement->company_id));
    }

    /** @return list<array{code: string, message: string}> */
    public function blockers(FinalSettlement $settlement): array
    {
        $out = [];
        foreach ($this->states($settlement) as $s) {
            if ($s['state'] === 'undecided') {
                $out[] = ['code' => $s['code'], 'message' => "Mandatory entitlement [{$s['code']}] has no recorded decision."];
            } elseif ($s['state'] === 'unsupported') {
                $out[] = ['code' => $s['code'], 'message' => "Entitlement [{$s['code']}] was marked included but the current calculation has no manual line carrying that code."];
            }
        }

        return $out;
    }

    public function supported(FinalSettlement $settlement, string $code, string $outcome): bool
    {
        if ($outcome === SettlementEntitlementDecision::OUTCOME_NOT_APPLICABLE) {
            return true;
        }

        return FinalSettlementLine::withoutGlobalScopes()
            ->where('company_id', $settlement->company_id)->where('final_settlement_id', $settlement->id)
            ->where('calculation_version', $settlement->calculation_version)
            ->where('is_manual', true)->where('entitlement_code', $code)->exists();
    }
}
