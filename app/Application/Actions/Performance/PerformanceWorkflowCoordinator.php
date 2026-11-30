<?php

namespace App\Application\Actions\Performance;

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Identity\Models\User;
use App\Domain\Performance\Enums\PerformanceEvaluationStatus;
use App\Domain\Performance\Models\PerformanceEvaluation;
use App\Domain\Performance\Models\PerformanceEvaluationEvent;
use App\Domain\Workflow\Enums\WorkflowState;
use App\Domain\Workflow\Exceptions\InvalidWorkflowTransitionException;
use App\Domain\Workflow\Models\WorkflowInstance;
use App\Domain\Workflow\Models\WorkflowInstanceStep;
use App\Domain\Workflow\Services\WorkflowTransitionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Keeps Performance's domain status and audit timeline aligned with the shared Workflow engine. */
class PerformanceWorkflowCoordinator
{
    public const OPERATION = 'performance_evaluation';

    public function __construct(
        private readonly WorkflowTransitionService $transitions,
        private readonly RecordPerformanceScoresAction $recordScores,
        private readonly ReportAccess $access,
    ) {}

    /** @param array<int, array{criterion_id: int, score?: int|float|string|null, comments?: ?string}> $scores */
    public function approve(WorkflowInstance $instance, User $actor, int $expectedStepOrder, array $scores = []): WorkflowInstance
    {
        return DB::transaction(function () use ($instance, $actor, $expectedStepOrder, $scores) {
            [$locked, $evaluation, $step] = $this->lockContext($instance);
            $this->assertAwaitingWorkflow($evaluation);
            $this->assertReviewerScope($actor, $evaluation, $step);

            if ($scores !== []) {
                $this->recordScores->execute($evaluation, $step->name, $actor->id, $scores);
            }

            $updated = $this->transitions->approve($locked, $actor, $expectedStepOrder);
            $this->syncStatus(
                $evaluation,
                $updated->status === WorkflowState::Approved
                    ? PerformanceEvaluationStatus::Approved
                    : PerformanceEvaluationStatus::AwaitingWorkflow,
                $actor,
            );

            return $updated;
        });
    }

    public function reject(WorkflowInstance $instance, User $actor, int $expectedStepOrder, string $reason): WorkflowInstance
    {
        return DB::transaction(function () use ($instance, $actor, $expectedStepOrder, $reason) {
            [$locked, $evaluation, $step] = $this->lockContext($instance);
            $this->assertAwaitingWorkflow($evaluation);
            $this->assertReviewerScope($actor, $evaluation, $step);

            $updated = $this->transitions->reject($locked, $actor, $expectedStepOrder, $reason);
            $this->syncStatus($evaluation, PerformanceEvaluationStatus::Rejected, $actor, $reason);

            return $updated;
        });
    }

    public function returnForChanges(WorkflowInstance $instance, User $actor, int $expectedStepOrder, string $reason): WorkflowInstance
    {
        return DB::transaction(function () use ($instance, $actor, $expectedStepOrder, $reason) {
            [$locked, $evaluation, $step] = $this->lockContext($instance);
            $this->assertAwaitingWorkflow($evaluation);
            $this->assertReviewerScope($actor, $evaluation, $step);

            $updated = $this->transitions->return($locked, $actor, $expectedStepOrder, $reason);
            $this->syncStatus($evaluation, PerformanceEvaluationStatus::Returned, $actor, $reason);

            return $updated;
        });
    }

    public function cancel(WorkflowInstance $instance, User $actor, string $reason): WorkflowInstance
    {
        return DB::transaction(function () use ($instance, $actor, $reason) {
            [$locked, $evaluation] = $this->lockContext($instance, requireCurrentStep: false);
            Gate::forUser($actor)->authorize('cancelPerformanceWorkflow', $evaluation);

            if (! in_array($evaluation->status, [PerformanceEvaluationStatus::AwaitingWorkflow, PerformanceEvaluationStatus::Returned], true)) {
                throw new InvalidWorkflowTransitionException('Only an in-flight or returned performance evaluation can be cancelled.');
            }

            // The coordinator checks the live employee scope; the shared engine checks this grant.
            $updated = $this->transitions->cancel($locked, $actor, $reason, ['performance.manage']);
            $this->syncStatus($evaluation, PerformanceEvaluationStatus::Cancelled, $actor, $reason);

            return $updated;
        });
    }

    public function resubmit(WorkflowInstance $instance, User $actor, ?string $note = null): WorkflowInstance
    {
        return DB::transaction(function () use ($instance, $actor, $note) {
            [$locked, $evaluation] = $this->lockContext($instance, requireCurrentStep: false);
            Gate::forUser($actor)->authorize('resubmit', $evaluation);

            if ($evaluation->status !== PerformanceEvaluationStatus::Returned) {
                throw new InvalidWorkflowTransitionException('Only a returned performance evaluation can be resubmitted.');
            }

            // The coordinator checks the live employee scope; the shared engine checks this grant.
            $updated = $this->transitions->resubmit($locked, $actor, $note, ['performance.manage']);
            $this->syncStatus($evaluation, PerformanceEvaluationStatus::AwaitingWorkflow, $actor, $note);

            return $updated;
        });
    }

    /** @return array{WorkflowInstance, PerformanceEvaluation, ?WorkflowInstanceStep} */
    private function lockContext(WorkflowInstance $instance, bool $requireCurrentStep = true): array
    {
        $locked = WorkflowInstance::withoutGlobalScopes()
            ->where('company_id', $instance->company_id)
            ->lockForUpdate()
            ->findOrFail($instance->id);

        abort_unless(
            $locked->operation_type === self::OPERATION
                && $locked->subject_type === (new PerformanceEvaluation)->getMorphClass()
                && $locked->subject_id !== null,
            404,
        );

        $evaluation = PerformanceEvaluation::withoutGlobalScopes()
            ->where('company_id', $locked->company_id)
            ->where('workflow_instance_id', $locked->id)
            ->lockForUpdate()
            ->findOrFail($locked->subject_id);

        return [$locked, $evaluation, $requireCurrentStep ? $locked->currentStep() : null];
    }

    private function assertAwaitingWorkflow(PerformanceEvaluation $evaluation): void
    {
        if ($evaluation->status !== PerformanceEvaluationStatus::AwaitingWorkflow) {
            throw new InvalidWorkflowTransitionException('The performance evaluation is not awaiting a workflow decision.');
        }
    }

    private function assertReviewerScope(User $actor, PerformanceEvaluation $evaluation, ?WorkflowInstanceStep $step): void
    {
        abort_if($step === null, 422, 'The performance workflow has no current approval step.');

        $permission = $step->is_final_approval
            ? 'performance.approve'
            : match ($step->approver_strategy_type) {
                'direct_manager', 'department_manager' => 'performance.review_manager',
                'hr' => 'performance.review_hr',
                default => 'performance.manage',
            };

        abort_unless(
            $this->access->canSeeEmployee(
                $actor,
                (int) $evaluation->company_id,
                $permission,
                (int) $evaluation->employee_id,
            ),
            403,
        );
    }

    private function syncStatus(
        PerformanceEvaluation $evaluation,
        PerformanceEvaluationStatus $to,
        User $actor,
        ?string $notes = null,
    ): void {
        $from = $evaluation->status;
        $evaluation->forceFill(['status' => $to])->save();

        PerformanceEvaluationEvent::create([
            'company_id' => $evaluation->company_id,
            'evaluation_id' => $evaluation->id,
            'from_status' => $from->value,
            'to_status' => $to->value,
            'actor_user_id' => $actor->id,
            'notes' => $notes,
            'created_at' => now(),
        ]);
    }
}
