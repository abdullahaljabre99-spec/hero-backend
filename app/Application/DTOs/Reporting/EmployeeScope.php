<?php

namespace App\Application\DTOs\Reporting;

use Illuminate\Database\Query\Builder;

/**
 * The set of employees a user may see through a reporting/search grant,
 * resolved from role_permission_scopes (docs/DECISIONS.md ADR-5). Immutable.
 *
 * A permission without scope rows fails closed. companyWide is true only when
 * the resolver finds an explicit company scope.
 *
 * Multiple required permissions are intersected. Within one permission, the
 * visible set is the UNION of its scoped rows: branch /
 * department / section ids (matched on the employee's CURRENT organization)
 * and direct reports under the scoped manager's current manager_id relation.
 * A direct-manager scope is additionally enforced as a required predicate.
 *  - a scope type with no implemented meaning (`team`: there is no team table)
 *    grants nothing — it fails closed.
 */
final class EmployeeScope
{
    /**
     * @param  list<int>  $branchIds
     * @param  list<int>  $departmentIds
     * @param  list<int>  $sectionIds
     * @param  list<int>  $employeeIds
     * @param  list<self>  $intersections
     * @param  list<self>  $alternatives
     */
    public function __construct(
        public readonly bool $companyWide,
        public readonly array $branchIds = [],
        public readonly array $departmentIds = [],
        public readonly array $sectionIds = [],
        public readonly array $employeeIds = [],
        private readonly array $intersections = [],
        private readonly ?int $managerEmployeeId = null,
        private readonly array $alternatives = [],
    ) {}

    public static function company(): self
    {
        return new self(true);
    }

    /**
     * Require an employee to match every permission scope, not the broadest one.
     *
     * @param  list<self>  $scopes
     */
    public static function intersection(array $scopes): self
    {
        if ($scopes === []) {
            return new self(false);
        }

        $scopes = array_values(array_filter($scopes, fn (self $scope) => ! $scope->companyWide));

        if ($scopes === []) {
            return self::company();
        }

        if (count($scopes) === 1) {
            return $scopes[0];
        }

        return new self(false, intersections: $scopes);
    }

    /**
     * Allow the union of alternative permission grants without widening
     * any individual grant's employee scope.
     *
     * @param  list<self>  $scopes
     */
    public static function union(array $scopes): self
    {
        $scopes = array_values(array_filter($scopes, fn (self $scope) => ! $scope->isEmpty()));
        if ($scopes === []) {
            return new self(false);
        }

        if (count(array_filter($scopes, fn (self $scope) => $scope->companyWide)) > 0) {
            return self::company();
        }

        if (count($scopes) === 1) {
            return $scopes[0];
        }

        return new self(false, alternatives: $scopes);
    }

    public function isEmpty(): bool
    {
        if ($this->alternatives !== []) {
            return false;
        }

        foreach ($this->intersections as $scope) {
            if ($scope->isEmpty()) {
                return true;
            }
        }

        if ($this->intersections !== []) {
            return false;
        }

        return ! $this->companyWide
            && $this->branchIds === [] && $this->departmentIds === []
            && $this->sectionIds === [] && $this->employeeIds === []
            && $this->managerEmployeeId === null;
    }

    public function managerEmployeeId(): ?int
    {
        if ($this->managerEmployeeId !== null) {
            return $this->managerEmployeeId;
        }

        foreach ($this->intersections as $scope) {
            $managerEmployeeId = $scope->managerEmployeeId();
            if ($managerEmployeeId !== null) {
                return $managerEmployeeId;
            }
        }

        foreach ($this->alternatives as $scope) {
            $managerEmployeeId = $scope->managerEmployeeId();
            if ($managerEmployeeId !== null) {
                return $managerEmployeeId;
            }
        }

        return null;
    }

    /**
     * Restrict an `employees` query (alias-free column names) to the scope.
     * The caller has already constrained company_id.
     */
    public function constrain(Builder $employees, string $prefix = ''): Builder
    {
        if ($this->alternatives !== []) {
            $employees->where(function (Builder $query) use ($prefix) {
                foreach ($this->alternatives as $scope) {
                    $query->orWhere(function (Builder $alternative) use ($scope, $prefix) {
                        $scope->constrain($alternative, $prefix);
                    });
                }
            });

            return $employees;
        }

        if ($this->intersections !== []) {
            foreach ($this->intersections as $scope) {
                $scope->constrain($employees, $prefix);
            }

            return $employees;
        }

        if ($this->companyWide) {
            return $employees;
        }

        if ($this->isEmpty()) {
            return $employees->whereRaw('1 = 0');
        }

        $hasAdditionalScopes = $this->branchIds !== []
            || $this->departmentIds !== []
            || $this->sectionIds !== []
            || ($this->employeeIds !== [] && $this->managerEmployeeId === null);

        if ($hasAdditionalScopes) {
            $employees->where(function (Builder $q) use ($prefix) {
                if ($this->branchIds !== []) {
                    $q->orWhereIn($prefix.'branch_id', $this->branchIds);
                }
                if ($this->departmentIds !== []) {
                    $q->orWhereIn($prefix.'department_id', $this->departmentIds);
                }
                if ($this->sectionIds !== []) {
                    $q->orWhereIn($prefix.'section_id', $this->sectionIds);
                }
                if ($this->employeeIds !== [] && $this->managerEmployeeId === null) {
                    $q->orWhereIn($prefix.'id', $this->employeeIds);
                }
            });
        }

        if ($this->managerEmployeeId !== null) {
            $outerPrefix = $prefix !== '' ? $prefix : 'employees.';
            $employees
                ->where($prefix.'manager_id', $this->managerEmployeeId)
                ->whereNull($prefix.'termination_date')
                ->whereNotIn($prefix.'status', ['terminated', 'resigned', 'inactive'])
                ->whereExists(function (Builder $manager) use ($outerPrefix) {
                    $manager->selectRaw('1')
                        ->from('employees as scoped_manager')
                        ->whereColumn('scoped_manager.id', $outerPrefix.'manager_id')
                        ->whereColumn('scoped_manager.company_id', $outerPrefix.'company_id')
                        ->whereNull('scoped_manager.termination_date')
                        ->whereNotIn('scoped_manager.status', ['terminated', 'resigned', 'inactive']);
                });
        }

        return $employees;
    }
}
