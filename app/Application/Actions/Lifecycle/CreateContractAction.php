<?php

namespace App\Application\Actions\Lifecycle;

use App\Domain\Employee\Models\Employee;
use App\Domain\Lifecycle\Enums\ContractStatus;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use App\Domain\Lifecycle\Models\Contract;
use Illuminate\Support\Facades\DB;

/**
 * Creates a contract for an employee. Multiple contracts per employee are
 * normal (history); only two ACTIVE contracts may not overlap in time —
 * renewing/superseding goes through ReplaceContractAction so the old
 * contract is preserved as `replaced`.
 */
class CreateContractAction
{
    /**
     * @param  array{contract_type: string, start_date: string, end_date?: ?string, salary_amount?: ?string, salary_currency?: ?string, file_reference?: ?string, notes?: ?string}  $data
     *
     * @throws LifecycleException
     */
    public function execute(Employee $employee, array $data, ?int $userId, ?int $ignoreContractId = null): Contract
    {
        $end = $data['end_date'] ?? null;

        if ($end !== null && $end < $data['start_date']) {
            throw LifecycleException::contractInvalidDates();
        }

        return DB::transaction(function () use ($employee, $data, $end, $userId, $ignoreContractId) {
            // Serialize concurrent contract creation for the same employee.
            Employee::withoutGlobalScopes()
                ->where('company_id', $employee->company_id)
                ->lockForUpdate()
                ->findOrFail($employee->id);

            $overlaps = Contract::forCompany($employee->company_id)
                ->where('employee_id', $employee->id)
                ->where('status', ContractStatus::Active->value)
                ->when($ignoreContractId, fn ($q) => $q->where('id', '!=', $ignoreContractId))
                ->when($end !== null, fn ($q) => $q->where('start_date', '<=', $end))
                ->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>=', $data['start_date']))
                ->exists();

            if ($overlaps) {
                throw LifecycleException::contractOverlap();
            }

            return Contract::create([
                'company_id' => $employee->company_id,
                'employee_id' => $employee->id,
                'contract_type' => $data['contract_type'],
                'start_date' => $data['start_date'],
                'end_date' => $end,
                'salary_amount' => $data['salary_amount'] ?? null,
                'salary_currency' => $data['salary_currency'] ?? null,
                'status' => ContractStatus::Active->value,
                'file_reference' => $data['file_reference'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by_user_id' => $userId,
            ])->fresh();
        });
    }
}
