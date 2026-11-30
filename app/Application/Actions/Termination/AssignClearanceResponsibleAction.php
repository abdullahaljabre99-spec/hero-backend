<?php

namespace App\Application\Actions\Termination;

use App\Domain\Identity\Models\User;
use App\Domain\Termination\Enums\TerminationCaseStatus;
use App\Domain\Termination\Exceptions\TerminationException;
use App\Domain\Termination\Models\ClearanceItem;
use App\Domain\Termination\Models\TerminationCase;
use App\Domain\Termination\Services\TerminationHistory;
use Illuminate\Support\Facades\DB;

class AssignClearanceResponsibleAction
{
    public function __construct(private readonly TerminationHistory $history) {}

    public function execute(ClearanceItem $item, ?int $responsibleUserId, int $actorUserId): ClearanceItem
    {
        if ($responsibleUserId !== null) {
            $sameCompany = User::query()->where('id', $responsibleUserId)->where('company_id', $item->company_id)->exists();
            if (! $sameCompany) {
                throw TerminationException::clearanceItemInvalid('The responsible user must belong to the same company.');
            }
        }

        return DB::transaction(function () use ($item, $responsibleUserId, $actorUserId) {
            $case = TerminationCase::withoutGlobalScopes()->where('company_id', $item->company_id)->lockForUpdate()->findOrFail($item->termination_case_id);
            if ($case->status !== TerminationCaseStatus::InClearance) {
                throw $case->status->isTerminal() ? TerminationException::caseClosed() : TerminationException::clearanceNotStarted();
            }

            $locked = ClearanceItem::withoutGlobalScopes()->where('company_id', $item->company_id)->lockForUpdate()->findOrFail($item->id);
            $previous = $locked->responsible_user_id;
            $locked->update(['responsible_user_id' => $responsibleUserId]);

            $this->history->record($case, 'clearance_responsible_assigned', $actorUserId, null, null,
                sprintf('Responsible user changed from %s to %s.', $previous ?? 'none', $responsibleUserId ?? 'none'), 'clearance_item', $locked->id);

            return $locked->fresh();
        });
    }
}
