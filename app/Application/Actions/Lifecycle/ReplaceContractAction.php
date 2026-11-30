<?php

namespace App\Application\Actions\Lifecycle;

use App\Domain\Employee\Models\Employee;
use App\Domain\Lifecycle\Enums\ContractStatus;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use App\Domain\Lifecycle\Models\Contract;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Renews/supersedes an active contract: the old row is preserved (status
 * `replaced`, end date trimmed to the day before the new start) and linked
 * to its successor. Nothing is deleted or rewritten beyond those two fields.
 */
class ReplaceContractAction
{
    public function __construct(private readonly CreateContractAction $createContract) {}

    /**
     * @param  array{contract_type: string, start_date: string, end_date?: ?string, salary_amount?: ?string, salary_currency?: ?string, file_reference?: ?string, notes?: ?string}  $data
     *
     * @throws LifecycleException
     */
    public function execute(Contract $contract, array $data, ?int $userId): Contract
    {
        return DB::transaction(function () use ($contract, $data, $userId) {
            $old = Contract::withoutGlobalScopes()
                ->where('company_id', $contract->company_id)
                ->lockForUpdate()
                ->findOrFail($contract->id);

            if ($old->status !== ContractStatus::Active) {
                throw LifecycleException::contractNotActive();
            }

            if ($data['start_date'] <= $old->start_date->toDateString()) {
                throw LifecycleException::contractInvalidDates();
            }

            $employee = Employee::withoutGlobalScopes()
                ->where('company_id', $old->company_id)
                ->findOrFail($old->employee_id);

            $new = $this->createContract->execute($employee, $data, $userId, $old->id);

            $dayBefore = CarbonImmutable::parse($data['start_date'])->subDay()->toDateString();
            $oldEnd = $old->end_date?->toDateString();

            $old->update([
                'status' => ContractStatus::Replaced->value,
                'end_date' => $oldEnd === null || $oldEnd > $dayBefore ? $dayBefore : $oldEnd,
                'replaced_by_contract_id' => $new->id,
            ]);

            return $new;
        });
    }
}
