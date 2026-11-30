<?php

namespace App\Application\Actions\Lifecycle;

use App\Domain\Lifecycle\Enums\EmployeeDocumentStatus;
use App\Domain\Lifecycle\Models\EmployeeDocument;
use Illuminate\Database\Query\Builder as QueryBuilder;

/** Idempotent expiry sweep for due documents within the caller's employee scope. */
class ExpireDueEmployeeDocumentsAction
{
    public function execute(int $companyId, QueryBuilder $employeeIds): int
    {
        return EmployeeDocument::forCompany($companyId)
            ->whereIn('employee_id', $employeeIds)
            ->where('status', EmployeeDocumentStatus::Active->value)
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<', now()->toDateString())
            ->update(['status' => EmployeeDocumentStatus::Expired->value, 'updated_at' => now()]);
    }
}
