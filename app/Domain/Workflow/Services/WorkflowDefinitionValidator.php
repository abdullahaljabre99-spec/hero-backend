<?php

namespace App\Domain\Workflow\Services;

use App\Domain\Workflow\Models\WorkflowDefinition;

/**
 * Structural rules a workflow definition must satisfy before it can be ACTIVE (F-06, F-09). One
 * implementation shared by the create/update requests, the activation path and the runtime guards,
 * so the API and the engine can never disagree about what a valid definition is.
 *
 * Rules, per condition set:
 *  - at least one step (a set with no steps would auto-approve everything);
 *  - step_order values are unique and form the consecutive sequence 1..n (no gaps, no duplicates),
 *    so "the next step" is unambiguous;
 *  - `is_final_approval` may only be set on the LAST step. A flag on an earlier step would let the
 *    engine finish the instance while later approval steps remain reachable, silently skipping them.
 *
 * Rules, per definition:
 *  - an ACTIVE definition has exactly one active default condition set (the runtime selector falls
 *    back to it when no conditional set matches). An inactive definition may have at most one.
 *
 * Parallel approvals are not supported by the schema (one current step at a time), so they are not
 * modelled here.
 */
final class WorkflowDefinitionValidator
{
    /**
     * @param  list<array<string, mixed>>  $conditionSets  each: ['is_default' => bool, 'status' => ?string, 'steps' => list<['step_order' => int, 'is_final_approval' => bool]>]
     * @return array<string, string> error path => message (empty when valid)
     */
    public function validate(array $conditionSets, string $definitionStatus): array
    {
        $errors = [];
        $defaults = 0;

        foreach (array_values($conditionSets) as $index => $set) {
            $isActiveSet = ($set['status'] ?? 'active') === 'active';

            if ($isActiveSet && ! empty($set['is_default'])) {
                $defaults++;
            }

            foreach ($this->validateSteps($set['steps'] ?? []) as $message) {
                $errors["condition_sets.{$index}.steps"] = $message;
            }
        }

        if ($defaults > 1) {
            $errors['condition_sets'] = 'Only one condition set may be marked as default.';
        } elseif ($defaults === 0 && $definitionStatus === 'active') {
            $errors['condition_sets'] = 'An active workflow definition requires exactly one default condition set.';
        }

        return $errors;
    }

    /** @param  list<array<string, mixed>>  $steps  @return list<string> */
    public function validateSteps(array $steps): array
    {
        if ($steps === []) {
            return ['A condition set needs at least one step.'];
        }

        $orders = array_map(fn ($step) => (int) ($step['step_order'] ?? 0), $steps);
        $sorted = $orders;
        sort($sorted);

        if (count($orders) !== count(array_unique($orders))) {
            return ['Step order values must be unique within a condition set.'];
        }

        if ($sorted !== range(1, count($orders))) {
            return ['Step order values must be consecutive, starting at 1, with no gaps.'];
        }

        $last = max($orders);
        foreach ($steps as $step) {
            if (! empty($step['is_final_approval']) && (int) $step['step_order'] !== $last) {
                return ['Only the last step of a condition set may be marked as final approval; an earlier final flag would skip the remaining approval steps.'];
            }
        }

        return [];
    }

    /** Validates a persisted definition (used before activation and by the runtime guard). @return array<string, string> */
    public function validateDefinition(WorkflowDefinition $definition, ?string $statusOverride = null): array
    {
        $sets = $definition->conditionSets()->with('steps')->get()->map(fn ($set) => [
            'status' => $set->status,
            'is_default' => (bool) $set->is_default,
            'steps' => $set->steps->map(fn ($step) => [
                'step_order' => $step->step_order,
                'is_final_approval' => (bool) $step->is_final_approval,
            ])->all(),
        ])->all();

        return $this->validate($sets, $statusOverride ?? $definition->status);
    }
}
