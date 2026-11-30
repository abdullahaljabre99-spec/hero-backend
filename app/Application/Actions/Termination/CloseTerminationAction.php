<?php

namespace App\Application\Actions\Termination;

use App\Domain\Employee\Models\Employee;
use App\Domain\Lifecycle\Enums\ContractStatus;
use App\Domain\Lifecycle\Models\Contract;
use App\Domain\Termination\Enums\FinalSettlementStatus;
use App\Domain\Termination\Enums\TerminationCaseStatus;
use App\Domain\Termination\Exceptions\TerminationException;
use App\Domain\Termination\Models\FinalSettlement;
use App\Domain\Termination\Models\TerminationCase;
use App\Domain\Termination\Models\TerminationReason;
use App\Domain\Termination\Services\TerminationBlockerService;
use App\Domain\Termination\Services\TerminationHistory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Closes the termination: settlement paid -> closed, case -> closed, employee final employment status,
 * active contracts ended. One transaction: all of it or none of it. Nothing is deleted; organisation,
 * contract, salary, payroll and termination history all stay. Idempotent: a closed case is an invalid
 * transition, so the employee final state and contract update can never run twice.
 */
class CloseTerminationAction
{
    public function __construct(
        private readonly TerminationHistory $history,
        private readonly TerminationBlockerService $blockers,
        private readonly SettleLiabilitiesOnTerminationCloseAction $settleLiabilities,
    ) {}

    /**
     * @throws TerminationException
     */
    public function execute(TerminationCase $case, int $userId): TerminationCase
    {
        if ($case->status === TerminationCaseStatus::Settlement) {
            $blockers = $this->blockers->evaluate($case, TerminationBlockerService::STAGE_CLOSE);
            if ($blockers !== []) {
                DB::transaction(function () use ($case, $userId, $blockers) {
                    $this->history->record($case, 'close_blocked', $userId, null, null, implode(' ', array_map(fn ($b) => $b['message'], $blockers)));
                });
                $this->history->notify('settlement.blocked', $case, null, $userId);
                throw TerminationException::blocked($blockers);
            }
        }

        return DB::transaction(function () use ($case, $userId) {
            $locked = TerminationCase::withoutGlobalScopes()->where('company_id', $case->company_id)->lockForUpdate()->findOrFail($case->id);

            if ($locked->status !== TerminationCaseStatus::Settlement) {
                throw TerminationException::invalidTransition($locked->status->value, TerminationCaseStatus::Closed->value);
            }

            $settlement = FinalSettlement::withoutGlobalScopes()
                ->where('company_id', $locked->company_id)->where('termination_case_id', $locked->id)->lockForUpdate()->first();

            if ($settlement === null || $settlement->status !== FinalSettlementStatus::Paid) {
                throw $settlement === null ? TerminationException::settlementMissing() : TerminationException::settlementNotPaid();
            }

            $effective = CarbonImmutable::parse($locked->effective_date)->startOfDay();
            if ($effective->greaterThan(CarbonImmutable::today())) {
                throw TerminationException::effectiveDateNotReached($effective->toDateString());
            }

            $this->history->syncManager($locked, $userId);

            $reason = TerminationReason::withoutGlobalScopes()->where('company_id', $locked->company_id)->findOrFail($locked->termination_reason_id);
            $finalStatus = in_array($reason->final_employee_status, TerminationReason::FINAL_STATUSES, true) ? $reason->final_employee_status : 'terminated';

            // Employee final state: status + termination_date only; the row and every history table stay.
            Employee::withoutGlobalScopes()->where('company_id', $locked->company_id)->whereKey($locked->employee_id)
                ->update(['status' => $finalStatus, 'termination_date' => $effective->toDateString()]);

            // Contracts: end the active contract(s) by status; dates/amounts are history and stay untouched.
            Contract::withoutGlobalScopes()
                ->where('company_id', $locked->company_id)->where('employee_id', $locked->employee_id)
                ->where('status', ContractStatus::Active->value)
                ->update(['status' => ContractStatus::Expired->value, 'terminated_by_case_id' => $locked->id]);

            $this->settleLiabilities->execute($locked, $settlement, $userId);

            $settlement->update(['status' => FinalSettlementStatus::Closed, 'closed_by_user_id' => $userId, 'closed_at' => now()]);

            $locked->update([
                'status' => TerminationCaseStatus::Closed,
                'closed_by_user_id' => $userId,
                'closed_at' => now(),
                'final_employee_status' => $finalStatus,
                'open_employee_key' => null,
            ]);

            $this->history->record($locked, 'termination_closed', $userId, TerminationCaseStatus::Settlement->value, TerminationCaseStatus::Closed->value,
                sprintf('Employee final status: %s; termination date %s.', $finalStatus, $effective->toDateString()), 'final_settlement', $settlement->id);
            $this->history->notify('termination.closed', $locked, $settlement->id, $userId);

            return $locked->fresh();
        });
    }
}
