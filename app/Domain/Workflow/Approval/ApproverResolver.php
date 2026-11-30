<?php

namespace App\Domain\Workflow\Approval;

use App\Domain\Workflow\Models\WorkflowInstanceStep;

/**
 * The generic extension point for resolving "who should act on this step".
 *
 * Phase 4 ships only NullApproverResolver (always unresolved) because real
 * strategies like 'direct_manager' or 'department_manager' require
 * Organization/Employee Core data that does not exist yet (prompt §6/§16).
 *
 * Later phases (5+) MUST bind their own implementation of this interface
 * into the container — e.g.
 *   $this->app->bind(ApproverResolver::class, EmployeeHierarchyApproverResolver::class);
 * — rather than the engine itself ever branching on approver_strategy_type
 * (prompt §17: the engine must not own business-module logic).
 */
interface ApproverResolver
{
    public function resolve(WorkflowInstanceStep $step): ApproverResolution;
}
