<?php

namespace App\Domain\Workflow\Services;

use App\Domain\Workflow\Exceptions\NoMatchingConditionSetException;
use App\Domain\Workflow\Models\WorkflowConditionSet;
use App\Domain\Workflow\Models\WorkflowDefinition;
use Illuminate\Support\Collection;

/**
 * Selects which WorkflowConditionSet applies for a given runtime context
 * (e.g. ['department_code' => 'HR', 'amount' => 6000]), per
 * docs/WORKFLOWS.md §4/§31 (Company A vs Company B leave example).
 *
 * Deliberately minimal: only supports exact-match equality and numeric
 * threshold operators (_gte/_lte suffix keys), which is enough to express
 * the documented examples (department condition, financial amount
 * threshold) without inventing a full rule-engine DSL — a business module
 * needing more expressive conditions can extend this later; the engine
 * itself must not grow business-specific logic (prompt §17).
 */
final class ConditionSetSelector
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function select(WorkflowDefinition $definition, array $context = []): WorkflowConditionSet
    {
        $conditionSets = $definition->conditionSets()
            ->where('status', 'active')
            ->orderBy('priority')
            ->get();

        $match = $conditionSets->first(fn (WorkflowConditionSet $set) => $this->matches($set, $context));

        $match ??= $conditionSets->first(fn (WorkflowConditionSet $set) => $set->is_default);

        if ($match === null) {
            throw new NoMatchingConditionSetException(
                "No workflow condition set matches the given context for definition [{$definition->id}], and no default condition set is configured."
            );
        }

        return $match;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function matches(WorkflowConditionSet $set, array $context): bool
    {
        $conditions = Collection::make($set->conditions ?? []);

        if ($conditions->isEmpty()) {
            return false; // an empty rule is not a match; use is_default for fallbacks.
        }

        return $conditions->every(function ($expected, string $key) use ($context) {
            if (str_ends_with($key, '_gte')) {
                $field = substr($key, 0, -4);

                return isset($context[$field]) && $context[$field] >= $expected;
            }

            if (str_ends_with($key, '_lte')) {
                $field = substr($key, 0, -4);

                return isset($context[$field]) && $context[$field] <= $expected;
            }

            return array_key_exists($key, $context) && $context[$key] === $expected;
        });
    }
}
