<?php

namespace App\Domain\Employee\Services;

use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;

/**
 * Resolves "who is this employee's direct/department manager" against LIVE
 * Employee/Organization data, i.e. the exact capability
 * docs/ARCHITECTURE.md §10A and ADR-2 say Phase 4's NullApproverResolver
 * was honestly waiting for.
 *
 * This class is deliberately independent of the Workflow domain's
 * ApproverResolver interface. It does not implement
 * App\Domain\Workflow\Approval\ApproverResolver directly, because that
 * interface's resolve(WorkflowInstanceStep $step) method requires knowing
 * how a WorkflowInstanceStep links back to a subject Employee — a schema
 * detail not available in the evidence supplied for this Phase 5 build
 * (see PHASE5_IMPLEMENTATION_REPORT.md, "Unresolved ambiguity"). Rather
 * than guess that linkage and risk silently-wrong approver resolution
 * (docs/CLAUDE.md §56, "never fake functionality"), Phase 5 delivers this
 * fully tested, self-contained resolution capability now. Wiring it behind
 * a concrete App\Domain\Workflow\Approval\ApproverResolver implementation
 * and rebinding it in AppServiceProvider is a small, mechanical follow-up
 * once WorkflowInstanceStep's actual subject-linking columns/relationships
 * are confirmed — it is intentionally NOT done in this delivery to avoid
 * fabricating that link.
 */
class ManagerChainResolver
{
    /**
     * "Direct Manager" condition (docs/WORKFLOWS.md §4). Returns the
     * User account linked to the employee's manager, or null if the
     * employee has no manager assigned, or the manager has no linked
     * User account (an employee is not required to have one —
     * docs/CLAUDE.md §7).
     */
    public function resolveDirectManagerUser(Employee $employee): ?User
    {
        $manager = $employee->manager;

        if ($manager === null) {
            return null;
        }

        return $manager->user;
    }

    /**
     * "Department Manager" condition (docs/WORKFLOWS.md §4). Walks up the
     * manager chain starting from the employee's own manager, returning
     * the first manager in the chain who is assigned to the SAME
     * department as the employee. Returns null if no such manager exists
     * in the chain, if the employee has no department assigned, or the
     * resolved manager has no linked User account.
     *
     * The chain walk is bounded (maxDepth) to guard against a
     * misconfigured circular manager_id chain producing an infinite
     * loop; the schema does not prevent such a cycle at the database
     * level (docs/DATABASE.md §43 lists integrity invariants but does
     * not include an anti-cycle constraint for manager_id), so this is
     * an application-layer safeguard, not a business rule.
     */
    public function resolveDepartmentManagerUser(Employee $employee, int $maxDepth = 20): ?User
    {
        if ($employee->department_id === null) {
            return null;
        }

        $current = $employee->manager;
        $depth = 0;

        while ($current !== null && $depth < $maxDepth) {
            if ($current->department_id === $employee->department_id) {
                return $current->user;
            }

            $current = $current->manager;
            $depth++;
        }

        return null;
    }
}
