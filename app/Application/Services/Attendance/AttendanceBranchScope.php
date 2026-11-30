<?php

namespace App\Application\Services\Attendance;

use Illuminate\Database\Eloquent\Builder;

final class AttendanceBranchScope
{
    /**
     * A null branch list represents an explicit company-wide grant. An empty
     * list is a valid scope that currently reaches no branches.
     *
     * @param  list<int>|null  $branchIds
     */
    public function __construct(
        private readonly int $companyId,
        private readonly ?array $branchIds,
    ) {}

    public function allowsBranch(?int $branchId): bool
    {
        if ($branchId === null) {
            return $this->branchIds === null;
        }

        return $this->branchIds === null || in_array($branchId, $this->branchIds, true);
    }

    public function isCompanyWide(): bool
    {
        return $this->branchIds === null;
    }

    public function companyId(): int
    {
        return $this->companyId;
    }

    public function applyTo(Builder $query, string $branchColumn = 'branch_id', string $companyColumn = 'company_id'): Builder
    {
        $query->where($companyColumn, $this->companyId);

        if ($this->branchIds !== null) {
            if ($this->branchIds === []) {
                return $query->whereRaw('1 = 0');
            }

            $query->whereIn($branchColumn, $this->branchIds);
        }

        return $query;
    }
}
