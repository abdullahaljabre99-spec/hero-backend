<?php

namespace App\Application\Actions\Termination;

use App\Domain\Termination\Enums\TerminationCaseStatus;
use App\Domain\Termination\Exceptions\TerminationException;
use App\Domain\Termination\Models\TerminationCase;
use App\Domain\Termination\Services\TerminationBlockerService;
use App\Domain\Termination\Services\TerminationHistory;
use Illuminate\Support\Facades\DB;

/** in_clearance -> settlement. Refused (and the refusal recorded) while required clearance is unresolved. */
class CompleteClearanceAction
{
    public function __construct(
        private readonly TerminationHistory $history,
        private readonly TerminationBlockerService $blockers,
    ) {}

    /**
     * @throws TerminationException
     */
    public function execute(TerminationCase $case, int $userId): TerminationCase
    {
        $blockers = array_values(array_filter(
            $this->blockers->evaluate($case, TerminationBlockerService::STAGE_PAYMENT),
            fn (array $b) => str_starts_with($b['code'], 'clearance_')
        ));

        if ($blockers !== []) {
            $this->recordBlocked($case, $userId, $blockers);
            throw TerminationException::blocked($blockers);
        }

        return DB::transaction(function () use ($case, $userId) {
            $locked = TerminationCase::withoutGlobalScopes()->where('company_id', $case->company_id)->lockForUpdate()->findOrFail($case->id);

            if ($locked->status !== TerminationCaseStatus::InClearance) {
                throw TerminationException::invalidTransition($locked->status->value, TerminationCaseStatus::Settlement->value);
            }

            $this->history->syncManager($locked, $userId);
            $locked->update(['status' => TerminationCaseStatus::Settlement]);
            $this->history->record($locked, 'clearance_completed', $userId, TerminationCaseStatus::InClearance->value, TerminationCaseStatus::Settlement->value);

            return $locked->fresh();
        });
    }

    /** @param array<int, array{code: string, message: string}> $blockers */
    private function recordBlocked(TerminationCase $case, int $userId, array $blockers): void
    {
        DB::transaction(fn () => $this->history->record($case, 'clearance_completion_blocked', $userId, null, null,
            implode(' ', array_map(fn ($b) => $b['message'], $blockers))));
    }
}
