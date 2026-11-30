<?php

namespace App\Policies;

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Identity\Models\User;
use App\Domain\Lifecycle\Models\SalaryChange;
use App\Domain\Lifecycle\Models\SalaryChangeRequest;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class SalaryChangeRequestPolicy extends LifecyclePolicy
{
    protected function prefix(): string
    {
        return 'salary_changes';
    }

    public function view(User $user, Model $record): bool
    {
        return $record instanceof SalaryChangeRequest
            && $this->canAccessRequest($user, $record, ['salary_changes.view', 'salary_changes.manage']);
    }

    public function update(User $user, Model $record): bool
    {
        return $record instanceof SalaryChangeRequest
            && $this->canAccessRequest($user, $record, ['salary_changes.manage']);
    }

    public function approve(User $user, SalaryChangeRequest $record): bool
    {
        return $this->canAccessRequest($user, $record, ['salary_changes.approve'])
            && ! $this->isSubject($user, $record);
    }

    public function execute(User $user, SalaryChangeRequest $record): bool
    {
        return $this->canAccessRequest($user, $record, ['salary_changes.execute'])
            && ! $this->isSubject($user, $record);
    }

    /**
     * A salary request may affect many employees. Every affected employee
     * must be inside one of the actor's current permission scopes.
     *
     * @param  list<string>  $permissions
     */
    private function canAccessRequest(User $user, SalaryChangeRequest $record, array $permissions): bool
    {
        $employees = DB::table('salary_changes')
            ->where('company_id', $record->company_id)
            ->where('salary_change_request_id', $record->id)
            ->select('employee_id');

        if (! $employees->exists()) {
            return false;
        }

        $access = app(ReportAccess::class);
        foreach ($permissions as $permission) {
            if ($access->scopeCoversEmployeeIds(
                $user,
                (int) $record->company_id,
                $permission,
                $this->employeeIds($record),
                'employee_id',
            )) {
                return true;
            }
        }

        return false;
    }

    private function employeeIds(SalaryChangeRequest $record): Builder
    {
        return DB::table('salary_changes')
            ->where('company_id', $record->company_id)
            ->where('salary_change_request_id', $record->id)
            ->select('employee_id');
    }

    /** The employee affected by the operation may never approve or execute it (self-approval baseline). */
    private function isSubject(User $user, SalaryChangeRequest $record): bool
    {
        if ($user->employee_id === null) {
            return false;
        }

        return SalaryChange::withoutGlobalScopes()
            ->where('company_id', $record->company_id)
            ->where('salary_change_request_id', $record->id)
            ->where('employee_id', $user->employee_id)
            ->exists();
    }
}
