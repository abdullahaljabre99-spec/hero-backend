<?php

namespace App\Domain\Notification\Services;

use App\Domain\Employee\Models\Employee;

/**
 * Resolves an announcement audience to employee ids of ONE company. Employees
 * whose employment has ended are not announced to.
 */
class AnnouncementAudienceResolver
{
    public const ENDED_STATUSES = ['terminated', 'resigned', 'inactive'];

    /**
     * @param  array{branch_ids?: list<int>, department_ids?: list<int>, section_ids?: list<int>, employee_ids?: list<int>}  $targets
     * @return list<int>
     */
    public function employeeIds(int $companyId, bool $everyone, array $targets): array
    {
        $query = Employee::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', self::ENDED_STATUSES));

        if (! $everyone) {
            $query->where(function ($q) use ($targets) {
                $q->whereRaw('1 = 0');
                foreach (['branch_ids' => 'branch_id', 'department_ids' => 'department_id', 'section_ids' => 'section_id', 'employee_ids' => 'id'] as $key => $column) {
                    if (! empty($targets[$key])) {
                        $q->orWhereIn($column, $targets[$key]);
                    }
                }
            });
        }

        return $query->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
}
