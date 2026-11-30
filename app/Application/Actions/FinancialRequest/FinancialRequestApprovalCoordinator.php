<?php

namespace App\Application\Actions\FinancialRequest;

use App\Application\Services\Workflow\RequestWorkflowGate;
use App\Domain\FinancialRequest\Exceptions\FinancialRequestException;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\Identity\Models\User;
use App\Domain\Workflow\Models\WorkflowInstance;
use App\Domain\Workflow\Services\WorkflowTransitionService;
use Illuminate\Support\Facades\DB;

/**
 * Spec §44 / §74 / §94: a company configures who approves a loan/advance. When the company has an
 * active `financial_request` workflow definition, the approval is governed by the shared engine
 * (resolved approver only, sequential steps, snapshotted instance) and the business transition
 * (TransitionFinancialRequestAction) runs ONLY once the engine reports the whole chain approved,
 * in the same transaction. Without a definition the existing permission-gated flow is unchanged
 * (the references define no mandatory approval chain for loans, so none is invented).
 */
class FinancialRequestApprovalCoordinator
{
    public const OPERATION = 'financial_request';

    public function __construct(
        private readonly RequestWorkflowGate $gate,
        private readonly WorkflowTransitionService $transitions,
        private readonly TransitionFinancialRequestAction $actions,
    ) {}

    /** @throws FinancialRequestException */
    public function submit(FinancialRequest $request, User $actor): FinancialRequest
    {
        return DB::transaction(function () use ($request, $actor) {
            $definition = $this->gate->assertCanSubmit($request->company_id, self::OPERATION);
            $submitted = $this->actions->submit($request);

            if ($definition !== null) {
                $instance = $this->gate->start($definition, $submitted, $actor, [
                    'amount' => (float) $submitted->amount,
                    'financial_request_type_id' => $submitted->financial_request_type_id,
                ]);
                $submitted->forceFill(['workflow_instance_id' => $instance->id])->save();
            }

            return $submitted->fresh();
        });
    }

    public function approve(FinancialRequest $request, User $actor, ?string $reason, ?int $expectedStepOrder = null): FinancialRequest
    {
        return DB::transaction(function () use ($request, $actor, $reason, $expectedStepOrder) {
            $locked = FinancialRequest::forCompany($request->company_id)->lockForUpdate()->findOrFail($request->id);

            if ($this->gate->mode($locked->company_id, self::OPERATION, $locked->workflow_instance_id) === RequestWorkflowGate::MODE_WORKFLOW) {
                $instance = WorkflowInstance::query()->findOrFail($locked->workflow_instance_id);
                $instance = $this->transitions->approve($instance, $actor, $expectedStepOrder ?? (int) $instance->current_step_order);

                if ($instance->status->value !== 'approved') {
                    return $locked->fresh(); // advanced to the next approver; no business effect yet
                }
            }

            return $this->actions->approve($locked, $actor->id, $reason);
        });
    }

    public function reject(FinancialRequest $request, User $actor, string $reason, ?int $expectedStepOrder = null): FinancialRequest
    {
        return DB::transaction(function () use ($request, $actor, $reason, $expectedStepOrder) {
            $locked = FinancialRequest::forCompany($request->company_id)->lockForUpdate()->findOrFail($request->id);

            if ($this->gate->mode($locked->company_id, self::OPERATION, $locked->workflow_instance_id) === RequestWorkflowGate::MODE_WORKFLOW) {
                $instance = WorkflowInstance::query()->findOrFail($locked->workflow_instance_id);
                $this->transitions->reject($instance, $actor, $expectedStepOrder ?? (int) $instance->current_step_order, $reason);
            }

            return $this->actions->reject($locked, $actor->id, $reason);
        });
    }

    public function cancel(FinancialRequest $request, User $actor): FinancialRequest
    {
        return DB::transaction(function () use ($request, $actor) {
            $locked = FinancialRequest::forCompany($request->company_id)->lockForUpdate()->findOrFail($request->id);

            $cancelled = $this->actions->cancel($locked);

            if ($locked->workflow_instance_id !== null) {
                $instance = WorkflowInstance::query()->find($locked->workflow_instance_id);
                if ($instance !== null && ! $instance->status->isTerminal()) {
                    $this->transitions->cancel($instance, $actor, 'Cancelled together with the financial request', ['financial_requests.manage']);
                }
            }

            return $cancelled;
        });
    }
}
