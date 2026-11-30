<?php

namespace App\Policies;

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Performance\Models\PerformanceEvaluation;
use Illuminate\Database\Eloquent\Model;

/**
 * Spec Article 59 workflow authorization. Each step has its own permission; the subject employee can
 * never perform the manager, HR, approval or closure steps on their own evaluation (Article 78:
 * employees cannot approve their own requests). The self-assessment step belongs to the subject
 * employee only. Tenant isolation: every ability is checked against the record's own company.
 */
class PerformanceEvaluationPolicy extends LifecyclePolicy
{
    public function __construct(private readonly ReportAccess $access) {}

    protected function prefix(): string
    {
        return 'performance';
    }

    public function viewAny(User $user, Company $company): bool
    {
        return $this->access->scopeForAvailablePermissions(
            $user,
            (int) $company->id,
            ['performance.view', 'performance.manage'],
        ) !== null;
    }

    public function view(User $user, Model $record): bool
    {
        return $this->isSubject($user, $record)
            || $this->access->canSeeEmployeeWithinAvailablePermissions(
                $user,
                (int) $record->company_id,
                ['performance.view', 'performance.manage'],
                (int) $record->employee_id,
            )
            || $this->canReviewAssignedEvaluation($user, $record);
    }

    public function canReviewAssignedEvaluation(User $user, Model $record): bool
    {
        if (! $record instanceof PerformanceEvaluation) {
            return false;
        }

        if ((int) $user->company_id !== (int) $record->company_id) {
            return false;
        }

        if ($this->isSelfActor($user, $record->employee_id)) {
            return false;
        }

        $step = $record->workflowInstance()->with('steps')->first()?->currentStep();
        if ($step === null || $step->resolved_approver_user_id === null) {
            return false;
        }

        $permission = $step->is_final_approval
            ? 'performance.approve'
            : match ($step->approver_strategy_type) {
                'direct_manager', 'department_manager' => 'performance.review_manager',
                'hr' => 'performance.review_hr',
                default => 'performance.manage',
            };

        return $this->access->canSeeEmployee(
            $user,
            (int) $record->company_id,
            $permission,
            (int) $record->employee_id,
        )
            && (int) $step->resolved_approver_user_id === (int) $user->id;
    }

    public function selfAssess(User $user, PerformanceEvaluation $record): bool
    {
        return $this->isSubject($user, $record);
    }

    public function reviewAsManager(User $user, PerformanceEvaluation $record): bool
    {
        return $this->allowsEmployeeOperation($user, (int) $record->company_id, (int) $record->employee_id, 'review_manager')
            && ! $this->isSelfActor($user, $record->employee_id);
    }

    public function reviewAsHr(User $user, PerformanceEvaluation $record): bool
    {
        return $this->allowsEmployeeOperation($user, (int) $record->company_id, (int) $record->employee_id, 'review_hr')
            && ! $this->isSelfActor($user, $record->employee_id);
    }

    public function approve(User $user, PerformanceEvaluation $record): bool
    {
        return $this->allowsEmployeeOperation($user, (int) $record->company_id, (int) $record->employee_id, 'approve')
            && ! $this->isSelfActor($user, $record->employee_id);
    }

    public function close(User $user, PerformanceEvaluation $record): bool
    {
        return $this->allowsEmployeeOperation($user, (int) $record->company_id, (int) $record->employee_id, 'manage')
            && ! $this->isSelfActor($user, $record->employee_id);
    }

    public function resubmit(User $user, PerformanceEvaluation $record): bool
    {
        if ((int) $user->company_id !== (int) $record->company_id) {
            return false;
        }

        if ($this->isSubject($user, $record)) {
            return true;
        }

        return $this->access->canSeeEmployeeWithinAnyGrantedPermission(
            $user,
            (int) $record->company_id,
            ['performance.manage'],
            (int) $record->employee_id,
        );
    }

    public function cancelPerformanceWorkflow(User $user, PerformanceEvaluation $record): bool
    {
        if ((int) $user->company_id !== (int) $record->company_id) {
            return false;
        }

        if ($this->isSubject($user, $record)) {
            return true;
        }

        return $this->access->canSeeEmployeeWithinAnyGrantedPermission(
            $user,
            (int) $record->company_id,
            ['workflow.instances.cancel', 'performance.manage'],
            (int) $record->employee_id,
        );
    }

    public function createForEmployee(User $user, Company $company, Employee $employee): bool
    {
        return (int) $employee->company_id === (int) $company->id
            && $this->allowsEmployeeOperation($user, (int) $company->id, (int) $employee->id, 'manage');
    }

    public function viewOwn(User $user, Company $company): bool
    {
        return $user->employee_id !== null && (int) $user->company_id === (int) $company->id;
    }

    private function isSubject(User $user, Model $record): bool
    {
        return $user->employee_id !== null
            && (int) $user->employee_id === (int) $record->employee_id
            && (int) $user->company_id === (int) $record->company_id;
    }

    private function allowsEmployeeOperation(User $user, int $companyId, int $employeeId, string $ability): bool
    {
        return $this->access->canSeeEmployee(
            $user,
            $companyId,
            $this->prefix().'.'.$ability,
            $employeeId,
        );
    }
}
