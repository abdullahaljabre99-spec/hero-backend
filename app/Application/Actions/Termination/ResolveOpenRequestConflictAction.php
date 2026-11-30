<?php

namespace App\Application\Actions\Termination;

use App\Domain\Termination\Exceptions\TerminationException;
use App\Domain\Termination\Models\TerminationCase;
use App\Domain\Termination\Models\TerminationOpenRequestConflict;
use App\Domain\Termination\Services\OpenRequestDetector;
use App\Domain\Termination\Services\TerminationHistory;
use Illuminate\Support\Facades\DB;

/**
 * Explicit resolution of one open request. The permitted resolutions never mutate the request:
 *  - acknowledged: a person consciously leaves it as it is (recorded with notes);
 *  - resolved_externally: it was decided/cancelled in its own module; verified here.
 */
class ResolveOpenRequestConflictAction
{
    public function __construct(
        private readonly OpenRequestDetector $detector,
        private readonly TerminationHistory $history,
    ) {}

    /**
     * @throws TerminationException
     */
    public function execute(TerminationOpenRequestConflict $conflict, string $resolution, string $notes, int $userId): TerminationOpenRequestConflict
    {
        return DB::transaction(function () use ($conflict, $resolution, $notes, $userId) {
            $locked = TerminationOpenRequestConflict::withoutGlobalScopes()
                ->where('company_id', $conflict->company_id)->lockForUpdate()->findOrFail($conflict->id);

            if ($locked->status === TerminationOpenRequestConflict::STATUS_RESOLVED) {
                throw TerminationException::conflictAlreadyResolved();
            }

            $case = TerminationCase::withoutGlobalScopes()->where('company_id', $locked->company_id)->findOrFail($locked->termination_case_id);

            if ($case->status->isTerminal()) {
                throw TerminationException::caseClosed();
            }

            if ($resolution === TerminationOpenRequestConflict::RESOLUTION_RESOLVED_EXTERNALLY
                && $this->detector->isStillOpen($case->company_id, $case->employee_id, $locked->request_type, (int) $locked->request_id)) {
                throw TerminationException::conflictStillOpen();
            }

            $locked->update([
                'status' => TerminationOpenRequestConflict::STATUS_RESOLVED,
                'resolution' => $resolution,
                'resolution_notes' => $notes,
                'resolved_by_user_id' => $userId,
                'resolved_at' => now(),
            ]);

            $this->history->record($case, 'open_request_resolved', $userId, null, null,
                sprintf('%s: %s', $resolution, $notes), $locked->request_type, (int) $locked->request_id);

            return $locked->fresh();
        });
    }
}
