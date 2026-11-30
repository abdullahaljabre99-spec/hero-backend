<?php

namespace App\Application\Actions\Termination;

use App\Domain\Termination\Models\TerminationCase;
use App\Domain\Termination\Models\TerminationOpenRequestConflict;
use App\Domain\Termination\Services\OpenRequestDetector;
use App\Domain\Termination\Services\TerminationHistory;
use Illuminate\Support\Collection;

/**
 * Detect -> preserve -> require explicit resolution (docs/CLAUDE.md §42). Idempotent: a request
 * already recorded for the case is never duplicated or re-opened. The requests themselves are never touched.
 */
class DetectOpenRequestConflictsAction
{
    public function __construct(
        private readonly OpenRequestDetector $detector,
        private readonly TerminationHistory $history,
    ) {}

    /**
     * @return Collection<int, TerminationOpenRequestConflict>
     */
    public function execute(TerminationCase $case, ?int $userId): Collection
    {
        $new = 0;

        foreach ($this->detector->detect($case->company_id, $case->employee_id) as $found) {
            $conflict = TerminationOpenRequestConflict::withoutGlobalScopes()->firstOrCreate(
                [
                    'termination_case_id' => $case->id,
                    'request_type' => $found['request_type'],
                    'request_id' => $found['request_id'],
                ],
                [
                    'company_id' => $case->company_id,
                    'status_at_detection' => $found['status'],
                    'detected_at' => now(),
                    'status' => TerminationOpenRequestConflict::STATUS_OPEN,
                ]
            );

            if ($conflict->wasRecentlyCreated) {
                $new++;
                $this->history->record($case, 'open_request_detected', $userId, null, null,
                    sprintf('%s #%d is "%s" in its own module.', $found['request_type'], $found['request_id'], $found['status']),
                    $found['request_type'], $found['request_id']);
            }
        }

        return TerminationOpenRequestConflict::withoutGlobalScopes()
            ->where('company_id', $case->company_id)->where('termination_case_id', $case->id)->orderBy('id')->get();
    }
}
