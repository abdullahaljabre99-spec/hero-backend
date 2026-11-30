<?php

namespace App\Application\Actions\Performance;

use App\Application\Services\Workflow\RequestWorkflowGate;
use App\Domain\Identity\Models\User;
use App\Domain\Performance\Enums\PerformanceEvaluationStatus;
use App\Domain\Performance\Exceptions\PerformanceException;
use App\Domain\Performance\Models\PerformanceEvaluation;
use App\Domain\Performance\Models\PerformanceEvaluationEvent;
use App\Domain\Workflow\Models\WorkflowDefinition;
use Illuminate\Support\Facades\DB;

/**
 * Performs exactly one documented step of the Article 59 workflow. The step must match the
 * evaluation's current status, so a stage can never be skipped, repeated or performed out of order.
 * The row is locked inside the transaction, so two concurrent submissions of the same step cannot both
 * succeed. Authorization is decided by the policy before this action runs.
 */
class AdvancePerformanceEvaluationAction
{
    public const STEPS = ['self', 'manager', 'hr', 'approve', 'close'];

    public function __construct(
        private readonly RecordPerformanceScoresAction $recordScores,
        private readonly RequestWorkflowGate $workflowGate,
    ) {}

    /**
     * @param  array<int, array{criterion_id: int, score?: int|float|string|null, comments?: ?string}>  $scores
     *
     * @throws PerformanceException
     */
    public function execute(int $companyId, int $evaluationId, string $step, int $userId, array $scores = [], ?string $notes = null): PerformanceEvaluation
    {
        return DB::transaction(function () use ($companyId, $evaluationId, $step, $userId, $scores, $notes) {
            /** @var PerformanceEvaluation $evaluation */
            $evaluation = PerformanceEvaluation::forCompany($companyId)->lockForUpdate()->findOrFail($evaluationId);
            $from = $evaluation->status;

            $expected = match ($step) {
                'approve' => $from === PerformanceEvaluationStatus::AwaitingApproval,
                'close' => $from === PerformanceEvaluationStatus::Approved,
                default => $from->stage() === $step,
            };

            if (! $expected) {
                throw PerformanceException::wrongStage($from->value, $step);
            }

            if (in_array($step, ['self', 'manager', 'hr'], true)) {
                $this->recordScores->execute($evaluation, $step, $userId, $scores);
            }

            $definition = null;
            if ($step === 'self' && $evaluation->workflow_definition_id !== null) {
                $to = PerformanceEvaluationStatus::AwaitingWorkflow;
                $definition = WorkflowDefinition::withoutGlobalScopes()
                    ->where('company_id', $companyId)
                    ->findOrFail($evaluation->workflow_definition_id);
            } else {
                $to = $from->next();
            }

            if ($to === null) {
                throw PerformanceException::wrongStage($from->value, $step);
            }

            $evaluation->forceFill([
                'status' => $to,
                'closed_at' => $to === PerformanceEvaluationStatus::Closed ? now() : $evaluation->closed_at,
            ])->save();

            PerformanceEvaluationEvent::create([
                'company_id' => $companyId,
                'evaluation_id' => $evaluation->id,
                'from_status' => $from->value,
                'to_status' => $to->value,
                'actor_user_id' => $userId,
                'notes' => $notes,
                'created_at' => now(),
            ]);

            if ($definition !== null) {
                $instance = $this->workflowGate->start($definition, $evaluation, User::query()->findOrFail($userId));
                $evaluation->forceFill(['workflow_instance_id' => $instance->id])->save();
            }

            return $evaluation->fresh();
        });
    }
}
