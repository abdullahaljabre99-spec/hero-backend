<?php

namespace App\Policies;

use App\Domain\Identity\Models\User;
use App\Domain\Company\Models\Company;
use App\Domain\Termination\Enums\FinalSettlementStatus;
use App\Domain\Termination\Models\ClearanceItem;
use App\Domain\Termination\Models\FinalSettlement;
use App\Domain\Termination\Models\TerminationCase;
use Illuminate\Database\Eloquent\Model;

/**
 * Phase 13 authorization (ADR-25 real permission keys, ADR-42). Separate keys per operation:
 * terminations.{view,manage,clearance,review,approve,payment,close}. The employee whose termination it is
 * can never perform any operation on it (self-action baseline, docs/MODULES.md §30); a user of another
 * company is always refused (EnforcesPayrollScope).
 */
class TerminationCasePolicy extends LifecyclePolicy
{
    protected function prefix(): string
    {
        return 'terminations';
    }

    public function view(User $user, Model $record): bool
    {
        return parent::view($user, $record);
    }

    public function update(User $user, Model $record): bool
    {
        return parent::update($user, $record) && ! $this->isSubject($user, $record);
    }

    public function createForEmployee(User $user, Company $company, int $employeeId): bool
    {
        return $this->canManagePayrollEmployee(
            $user,
            $company->id,
            'terminations.manage',
            $employeeId,
        ) && ! $this->isSelfActor($user, $employeeId);
    }

    public function clearance(User $user, Model $record): bool
    {
        return $this->canManageEmployee($user, $record, 'clearance') && ! $this->isSubject($user, $record);
    }

    public function review(User $user, Model $record): bool
    {
        return $this->canManageEmployee($user, $record, 'review') && ! $this->isSubject($user, $record);
    }

    public function approve(User $user, Model $record): bool
    {
        return $this->canManageEmployee($user, $record, 'approve') && ! $this->isSubject($user, $record);
    }

    public function payment(User $user, Model $record): bool
    {
        return $this->canManageEmployee($user, $record, 'payment') && ! $this->isSubject($user, $record);
    }

    /** Decide mandatory settlement entitlements (included / not applicable). */
    public function determine(User $user, Model $record): bool
    {
        return $this->canManageEmployee($user, $record, 'determine') && ! $this->isSubject($user, $record);
    }

    /** Enter free-form manual settlement amounts. */
    public function manualAmounts(User $user, Model $record): bool
    {
        return $this->canManageEmployee($user, $record, 'manual_amounts') && ! $this->isSubject($user, $record);
    }

    public function close(User $user, Model $record): bool
    {
        return $this->canManageEmployee($user, $record, 'close') && ! $this->isSubject($user, $record);
    }

    /**
     * Permission required to move a settlement INTO $target (or to reject/return it from its current step):
     * review steps need `review`; the management decision needs `approve`.
     */
    public function settlementStep(User $user, TerminationCase $case, FinalSettlement $settlement, FinalSettlementStatus $target): bool
    {
        $ability = match (true) {
            $target === FinalSettlementStatus::Approved => 'approve',
            in_array($target, [FinalSettlementStatus::Rejected, FinalSettlementStatus::Calculated], true)
                && $settlement->status === FinalSettlementStatus::ManagementReview => 'approve',
            default => 'review',
        };

        return $this->canManagePayrollEmployee(
            $user,
            $case->company_id,
            'terminations.'.$ability,
            $case->employee_id,
        ) && ! $this->isSubject($user, $case);
    }

    private function canManageEmployee(User $user, Model $record, string $ability): bool
    {
        $employeeId = $this->employeeId($record);

        return $employeeId !== null
            && $this->canManagePayrollEmployee(
                $user,
                $record->company_id,
                'terminations.'.$ability,
                $employeeId,
            );
    }

    private function employeeId(Model $record): ?int
    {
        $employeeId = match (true) {
            $record instanceof TerminationCase,
            $record instanceof FinalSettlement => $record->employee_id,
            $record instanceof ClearanceItem => TerminationCase::withoutGlobalScopes()
                ->where('company_id', $record->company_id)
                ->whereKey($record->termination_case_id)
                ->value('employee_id'),
            default => null,
        };

        return $employeeId === null ? null : (int) $employeeId;
    }

    private function isSubject(User $user, Model $record): bool
    {
        return $this->isSelfActor($user, $this->employeeId($record));
    }
}
