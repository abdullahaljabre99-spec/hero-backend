<?php

namespace App\Application\Actions\Overtime;

use App\Application\Services\Overtime\OvertimeActionAccess;
use App\Domain\Identity\Models\User;
use App\Domain\Overtime\Enums\OvertimeResultStatus;
use App\Domain\Overtime\Exceptions\OvertimeTransitionException;
use App\Domain\Overtime\Models\OvertimeResult;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * docs/WORKFLOWS.md §11 "Hours Approval" step, rejection path. A rejected
 * result remains in history (never deleted) and is not eligible for
 * payroll (docs/CLAUDE.md §20 "Overtime is NOT automatically payable").
 */
class RejectOvertimeHoursAction
{
    public function __construct(private readonly OvertimeActionAccess $actionAccess) {}

    /**
     * @throws OvertimeTransitionException
     * @throws ModelNotFoundException
     */
    public function execute(int $companyId, int $resultId, User $actor, string $rejectionReason): OvertimeResult
    {
        return DB::transaction(function () use ($companyId, $resultId, $actor, $rejectionReason) {
            /** @var OvertimeResult $result */
            $result = OvertimeResult::forCompany($companyId)->lockForUpdate()->findOrFail($resultId);
            $this->actionAccess->authorizeEmployee(
                $actor,
                $companyId,
                (int) $result->employee_id,
                'overtime.results.reject_hours',
                excludeOwnEmployee: true,
            );

            $current = $result->status instanceof OvertimeResultStatus
                ? $result->status
                : OvertimeResultStatus::from($result->status);

            if (! $current->canTransitionTo(OvertimeResultStatus::Rejected)) {
                throw new OvertimeTransitionException($current->value, OvertimeResultStatus::Rejected->value, 'overtime result');
            }

            $result->forceFill([
                'status' => OvertimeResultStatus::Rejected,
                'hours_decided_by_user_id' => $actor->id,
                'hours_decided_at' => now(),
                'rejection_reason' => $rejectionReason,
            ])->save();

            return $result->fresh();
        });
    }
}
