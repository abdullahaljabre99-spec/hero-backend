<?php

namespace App\Application\Actions\Performance;

use App\Domain\Performance\Exceptions\PerformanceException;
use App\Domain\Performance\Models\PerformanceCriterion;
use App\Domain\Performance\Models\PerformanceEvaluation;
use App\Domain\Performance\Models\PerformanceScore;

/** Persists configurable criterion scores without applying an undocumented scale or formula. */
class RecordPerformanceScoresAction
{
    /** @param array<int, array{criterion_id: int, score?: int|float|string|null, comments?: ?string}> $scores */
    public function execute(PerformanceEvaluation $evaluation, string $stage, int $userId, array $scores): void
    {
        $ids = array_map(fn ($row) => (int) $row['criterion_id'], $scores);

        if (count($ids) !== count(array_unique($ids))) {
            throw PerformanceException::duplicateCriterion();
        }

        $valid = PerformanceCriterion::query()
            ->where('company_id', $evaluation->company_id)
            ->where('template_id', $evaluation->template_id)
            ->whereIn('id', $ids)
            ->pluck('id')
            ->all();

        if (count($valid) !== count($ids)) {
            throw PerformanceException::unknownCriterion();
        }

        foreach ($scores as $row) {
            PerformanceScore::updateOrCreate(
                [
                    'evaluation_id' => $evaluation->id,
                    'criterion_id' => (int) $row['criterion_id'],
                    'stage' => $stage,
                    'company_id' => $evaluation->company_id,
                ],
                [
                    'score' => $row['score'] ?? null,
                    'comments' => $row['comments'] ?? null,
                    'submitted_by_user_id' => $userId,
                ],
            );
        }
    }
}
