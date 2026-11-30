<?php

namespace App\Application\Actions\Leave;

use App\Domain\Leave\Models\LeaveBalanceAccount;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveBalanceService;

/**
 * docs/MODULES.md §15 "Adjustment" — manual HR correction to a balance
 * (e.g. correcting a migration error, a one-off grant). Always ledgered via
 * LeaveBalanceService::manualAdjustment, never a direct column write.
 */
class AdjustLeaveBalanceAction
{
    public function __construct(
        private readonly LeaveBalanceService $balanceService,
    ) {}

    public function execute(
        int $companyId,
        int $employeeId,
        int $leaveTypeId,
        int $periodYear,
        float $signedDays,
        string $reason,
        int $actorUserId,
    ): LeaveBalanceAccount {
        LeaveType::forCompany($companyId)->findOrFail($leaveTypeId);

        $account = $this->balanceService->findOrCreateAccount($companyId, $employeeId, $leaveTypeId, $periodYear);
        $this->balanceService->manualAdjustment($account, $signedDays, $reason, $actorUserId);

        return $account->fresh();
    }
}
