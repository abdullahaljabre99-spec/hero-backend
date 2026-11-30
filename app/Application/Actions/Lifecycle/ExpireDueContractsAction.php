<?php

namespace App\Application\Actions\Lifecycle;

use App\Domain\Lifecycle\Enums\ContractStatus;
use App\Domain\Lifecycle\Models\Contract;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Idempotent expiry sweep: active contracts due before today are expired
 * only for employees in the caller's authorized scope.
 */
class ExpireDueContractsAction
{
    public function execute(int $companyId, QueryBuilder $employeeIds): int
    {
        return Contract::forCompany($companyId)
            ->whereIn('employee_id', $employeeIds)
            ->where('status', ContractStatus::Active->value)
            ->whereNotNull('end_date')
            ->whereDate('end_date', '<', now()->toDateString())
            ->update(['status' => ContractStatus::Expired->value, 'updated_at' => now()]);
    }
}
