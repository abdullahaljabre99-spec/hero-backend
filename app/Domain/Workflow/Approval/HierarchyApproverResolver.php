<?php

namespace App\Domain\Workflow\Approval;

use App\Domain\Company\Concerns\CompanyScope;
use App\Domain\Employee\Models\Employee;
use App\Domain\Employee\Services\ManagerChainResolver;
use App\Domain\Identity\Models\User;
use App\Domain\Workflow\Models\WorkflowInstance;
use App\Domain\Workflow\Models\WorkflowInstanceStep;

/**
 * The production ApproverResolver: resolves the approver of a step from live organizational data
 * when it becomes current. Manager-based assignments are revalidated when a decision is made so a
 * former manager cannot retain authority after the reporting line changes.
 *
 * Fail-closed by construction: every path that cannot produce exactly one valid, active, same-company
 * user returns unresolved/failed. A step that is not Resolved can never be approved
 * (see WorkflowTransitionService). Nothing here ever guesses, falls back to "any HR user" or picks
 * the first of several candidates.
 *
 * Supported strategies (approver_strategy_type) and their configuration:
 *  - direct_manager      : the subject employee's manager's user account.
 *  - department_manager  : first manager up the chain in the subject's own department.
 *  - job_title           : config {job_id}; exactly ONE active employee with that job (excluding the
 *                          subject) must have a linked user — zero or several is a failure, never a guess.
 *  - user | hr           : config {user_id}; the company's explicitly designated approver. How a
 *                          company designates "HR" is not defined in the documents, so it is an explicit
 *                          named user chosen in the workflow definition rather than an inferred role.
 * Any other strategy is unresolved: the engine does not invent strategies.
 */
final class HierarchyApproverResolver implements ApproverResolver
{
    public function __construct(private readonly ManagerChainResolver $chain) {}

    public function resolve(WorkflowInstanceStep $step): ApproverResolution
    {
        $instance = WorkflowInstance::query()->withoutGlobalScope(CompanyScope::class)->find($step->workflow_instance_id);

        if ($instance === null) {
            return ApproverResolution::failed('The workflow instance of this step no longer exists.');
        }

        $subjectEmployee = $this->subjectEmployee($instance);
        $strategy = (string) $step->approver_strategy_type;
        $config = (array) ($step->approver_strategy_config ?? []);

        $candidate = match ($strategy) {
            'direct_manager' => $this->needsSubject($subjectEmployee, $strategy, fn (Employee $e) => $this->chain->resolveDirectManagerUser($e)),
            'department_manager' => $this->needsSubject($subjectEmployee, $strategy, fn (Employee $e) => $this->chain->resolveDepartmentManagerUser($e)),
            'job_title' => $this->byJobTitle($instance, $subjectEmployee, $config),
            'user', 'hr' => $this->byDesignatedUser($instance, $config),
            default => ApproverResolution::unresolved("Approver strategy [{$strategy}] is not supported by the resolver."),
        };

        if ($candidate instanceof ApproverResolution) {
            return $candidate;
        }

        return $this->validate($candidate, $instance, $subjectEmployee, $strategy);
    }

    /** @param  callable(Employee): ?User  $find */
    private function needsSubject(?Employee $subject, string $strategy, callable $find): User|ApproverResolution|null
    {
        if ($subject === null) {
            return ApproverResolution::unresolved("Strategy [{$strategy}] needs the request's employee, but the workflow subject has none.");
        }

        return $find($subject) ?? ApproverResolution::failed("No {$strategy} with a user account could be found for the employee.");
    }

    private function byJobTitle(WorkflowInstance $instance, ?Employee $subject, array $config): User|ApproverResolution
    {
        $jobId = $config['job_id'] ?? null;
        if (! is_numeric($jobId)) {
            return ApproverResolution::failed('Strategy [job_title] requires approver_strategy_config.job_id.');
        }

        $holders = Employee::query()->withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $instance->company_id)
            ->where('job_id', (int) $jobId)
            ->where('status', 'active')
            ->when($subject !== null, fn ($q) => $q->where('id', '!=', $subject->id))
            ->get();

        $users = $holders->map(fn (Employee $e) => User::query()->where('employee_id', $e->id)->where('company_id', $instance->company_id)->first())->filter()->values();

        if ($users->count() !== 1) {
            return ApproverResolution::failed('Strategy [job_title] needs exactly one eligible job holder with a user account; found '.$users->count().'.');
        }

        return $users->first();
    }

    private function byDesignatedUser(WorkflowInstance $instance, array $config): User|ApproverResolution
    {
        $userId = $config['user_id'] ?? null;
        if (! is_numeric($userId)) {
            return ApproverResolution::failed('This strategy requires approver_strategy_config.user_id (the explicitly designated approver).');
        }

        return User::query()->where('company_id', $instance->company_id)->find((int) $userId)
            ?? ApproverResolution::failed('The designated approver does not exist in this company.');
    }

    private function validate(?User $user, WorkflowInstance $instance, ?Employee $subject, string $strategy): ApproverResolution
    {
        if ($user === null) {
            return ApproverResolution::failed("Strategy [{$strategy}] produced no approver.");
        }

        if ($user->company_id !== $instance->company_id) {
            return ApproverResolution::failed('The resolved approver belongs to a different company.');
        }

        if ($user->status !== 'active') {
            return ApproverResolution::failed('The resolved approver\'s account is not active.');
        }

        if ($subject !== null && $user->employee_id !== null && (int) $user->employee_id === (int) $subject->id) {
            return ApproverResolution::failed('The resolved approver is the request\'s own employee; self-approval is not allowed.');
        }

        return ApproverResolution::resolved($user->id);
    }

    private function subjectEmployee(WorkflowInstance $instance): ?Employee
    {
        $subject = $instance->subject;

        $employeeId = match (true) {
            $subject instanceof Employee => $subject->id,
            $subject !== null => $subject->getAttribute('employee_id'),
            default => null,
        };

        if ($employeeId === null) {
            return null;
        }

        return Employee::query()->withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $instance->company_id)->find($employeeId);
    }
}
