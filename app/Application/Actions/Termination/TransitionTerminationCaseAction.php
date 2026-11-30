<?php

namespace App\Application\Actions\Termination;

use App\Domain\Termination\Enums\FinalSettlementStatus;
use App\Domain\Termination\Enums\TerminationCaseStatus;
use App\Domain\Termination\Exceptions\TerminationException;
use App\Domain\Termination\Models\ClearanceItem;
use App\Domain\Termination\Models\ClearanceItemDefinition;
use App\Domain\Termination\Models\FinalSettlement;
use App\Domain\Termination\Models\TerminationCase;
use App\Domain\Termination\Services\TerminationHistory;
use Illuminate\Support\Facades\DB;

/**
 * The single state machine for the termination case itself (submit, start clearance, reject, cancel).
 * Every transition re-reads the row under a lock, so two concurrent calls cannot both succeed, and an
 * invalid or repeated transition is refused server-side. Terminal states release the one-open-case key.
 * Settlement-driven transitions (-> settlement, -> closed) are owned by their own actions.
 */
class TransitionTerminationCaseAction
{
    public function __construct(
        private readonly TerminationHistory $history,
        private readonly DetectOpenRequestConflictsAction $detectConflicts,
    ) {}

    /**
     * @throws TerminationException
     */
    public function execute(TerminationCase $case, TerminationCaseStatus $target, int $userId, ?string $reason = null): TerminationCase
    {
        if (in_array($target, [TerminationCaseStatus::Settlement, TerminationCaseStatus::Closed], true)) {
            throw TerminationException::invalidTransition($case->status->value, $target->value);
        }

        return DB::transaction(function () use ($case, $target, $userId, $reason) {
            $locked = TerminationCase::withoutGlobalScopes()
                ->where('company_id', $case->company_id)->lockForUpdate()->findOrFail($case->id);

            $current = $locked->status;
            if (! $current->canTransitionTo($target)) {
                throw TerminationException::invalidTransition($current->value, $target->value);
            }

            $this->history->syncManager($locked, $userId);

            $attributes = ['status' => $target];

            switch ($target) {
                case TerminationCaseStatus::Submitted:
                    $attributes['submitted_at'] = now();
                    break;
                case TerminationCaseStatus::Rejected:
                    $attributes += ['rejected_by_user_id' => $userId, 'rejected_at' => now(), 'rejection_reason' => $reason, 'open_employee_key' => null];
                    break;
                case TerminationCaseStatus::Cancelled:
                    $this->cancelSettlement($locked, $userId);
                    $attributes += ['cancelled_by_user_id' => $userId, 'cancelled_at' => now(), 'open_employee_key' => null];
                    break;
                default:
                    break;
            }

            $locked->update($attributes);

            if ($target === TerminationCaseStatus::InClearance) {
                $this->openClearance($locked, $userId);
            }

            $this->history->record($locked, 'status_changed', $userId, $current->value, $target->value, $reason);

            if ($target === TerminationCaseStatus::Submitted) {
                $this->history->notify('termination.submitted', $locked, null, $userId);
            }
            if ($target === TerminationCaseStatus::InClearance) {
                $this->history->notify('termination.clearance_pending', $locked, null, $userId);
            }

            return $locked->fresh();
        });
    }

    /** Generates the company's checklist (snapshots) and records the employee's open requests. */
    private function openClearance(TerminationCase $case, int $userId): void
    {
        $definitions = ClearanceItemDefinition::withoutGlobalScopes()
            ->where('company_id', $case->company_id)->where('is_active', true)->orderBy('id')->get();

        foreach ($definitions as $definition) {
            ClearanceItem::withoutGlobalScopes()->create([
                'company_id' => $case->company_id,
                'termination_case_id' => $case->id,
                'clearance_item_definition_id' => $definition->id,
                'name' => $definition->name,
                'category' => $definition->category,
                'is_required' => $definition->is_required,
                'required_document_type_id' => $definition->required_document_type_id,
                'responsible_user_id' => $definition->default_responsible_user_id,
            ]);
        }

        $this->history->record($case, 'clearance_started', $userId, null, null, sprintf('%d clearance item(s) generated from the company checklist.', $definitions->count()));

        $this->detectConflicts->execute($case, $userId);
    }

    /** A paid settlement cannot be undone by cancelling; before that it is cancelled with the case. */
    private function cancelSettlement(TerminationCase $case, int $userId): void
    {
        $settlement = FinalSettlement::withoutGlobalScopes()
            ->where('company_id', $case->company_id)->where('termination_case_id', $case->id)->lockForUpdate()->first();

        if ($settlement === null) {
            return;
        }

        if (in_array($settlement->status, [FinalSettlementStatus::Paid, FinalSettlementStatus::Closed], true)) {
            throw TerminationException::settlementAlreadyPaid();
        }

        if (! $settlement->status->isTerminal()) {
            $settlement->update(['status' => FinalSettlementStatus::Cancelled]);
            $this->history->record($case, 'settlement_cancelled', $userId, null, FinalSettlementStatus::Cancelled->value, null, 'final_settlement', $settlement->id);
        }
    }
}
