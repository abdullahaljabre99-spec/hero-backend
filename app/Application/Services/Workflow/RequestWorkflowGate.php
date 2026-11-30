<?php

namespace App\Application\Services\Workflow;

use App\Application\Actions\Workflow\StartWorkflowInstanceAction;
use App\Domain\Identity\Models\User;
use App\Domain\Workflow\Exceptions\WorkflowRequiredException;
use App\Domain\Workflow\Models\WorkflowDefinition;
use App\Domain\Workflow\Models\WorkflowInstance;
use Illuminate\Database\Eloquent\Model;

/**
 * Reusable bridge between a business request (leave, ...) and the generic workflow engine.
 *
 *  - submit: starts an instance when the company has an active definition for the operation;
 *    fails closed when the operation is required (workflow_enforcement.always_required, plus any
 *    env-added types) but no definition exists.
 *  - decide: a request WITH an instance is decided only through the engine (resolved approver only);
 *    a request WITHOUT one is refused when a definition exists or one is required. The legacy flat
 *    path remains only for operation types that are neither required nor configured; leave requests
 *    can never reach it.
 */
class RequestWorkflowGate
{
    public const MODE_WORKFLOW = 'workflow';

    public const MODE_LEGACY = 'legacy';

    public function __construct(private readonly StartWorkflowInstanceAction $start) {}

    public function definitionFor(int $companyId, string $operationType): ?WorkflowDefinition
    {
        return WorkflowDefinition::query()
            ->where('company_id', $companyId)
            ->where('operation_type', $operationType)
            ->where('status', 'active')
            ->orderByDesc('version')
            ->first();
    }

    /** @throws WorkflowRequiredException */
    public function assertCanSubmit(int $companyId, string $operationType): ?WorkflowDefinition
    {
        $definition = $this->definitionFor($companyId, $operationType);

        if ($definition === null && $this->isRequired($operationType)) {
            throw new WorkflowRequiredException("No active approval workflow is configured for [{$operationType}]; the request cannot be submitted until the company defines one.");
        }

        return $definition;
    }

    public function start(WorkflowDefinition $definition, Model $subject, User $actor, array $context = []): WorkflowInstance
    {
        return $this->start->execute($definition, $subject, $actor, $context);
    }

    /**
     * @return self::MODE_WORKFLOW|self::MODE_LEGACY
     *
     * @throws WorkflowRequiredException
     */
    public function mode(int $companyId, string $operationType, ?int $workflowInstanceId): string
    {
        if ($workflowInstanceId !== null) {
            return self::MODE_WORKFLOW;
        }

        if ($this->definitionFor($companyId, $operationType) !== null || $this->isRequired($operationType)) {
            throw new WorkflowRequiredException("This [{$operationType}] request has no approval workflow instance but the company requires one; it cannot be decided.");
        }

        return self::MODE_LEGACY;
    }

    private function isRequired(string $operationType): bool
    {
        $required = array_merge(
            (array) config('workflow_enforcement.always_required', []),
            (array) config('workflow_enforcement.require_definition_for', []),
        );

        return in_array($operationType, $required, true);
    }
}
