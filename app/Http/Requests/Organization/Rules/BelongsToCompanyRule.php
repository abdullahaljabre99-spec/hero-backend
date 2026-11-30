<?php

namespace App\Http\Requests\Organization\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Validates that a given parent-entity id (e.g. branch_id, department_id)
 * belongs to the expected company. Used wherever a request references
 * another organization entity as a parent, so a request can never attach a
 * child to a parent owned by a different company — this is the
 * application/validation-layer half of tenant isolation; the database-level
 * half is the composite foreign keys on the organization tables themselves.
 */
class BelongsToCompanyRule implements ValidationRule
{
    /**
     * @param  class-string<Model>  $modelClass
     */
    public function __construct(
        private readonly string $modelClass,
        private readonly int $companyId,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null) {
            return;
        }

        $exists = $this->modelClass::query()
            ->when(true, fn (Builder $query) => $query->withoutGlobalScopes())
            ->where('id', $value)
            ->where('company_id', $this->companyId)
            ->exists();

        if (! $exists) {
            $fail('The selected '.$attribute.' does not belong to this company.');
        }
    }
}
