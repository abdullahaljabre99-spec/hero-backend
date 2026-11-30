<?php

namespace App\Application\Actions\Lifecycle;

use App\Domain\Lifecycle\Enums\ContractStatus;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use App\Domain\Lifecycle\Models\Contract;
use Illuminate\Support\Facades\DB;

/**
 * Only an ACTIVE contract may be amended, and only in non-identity fields
 * (end date, salary reference, file, notes). `contract_type` and
 * `start_date` are immutable: changing them is a new contract via Replace,
 * which keeps the old one as history.
 */
class UpdateContractAction
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(Contract $contract, array $data): Contract
    {
        return DB::transaction(function () use ($contract, $data) {
            $locked = Contract::withoutGlobalScopes()
                ->where('company_id', $contract->company_id)
                ->lockForUpdate()
                ->findOrFail($contract->id);

            if ($locked->status !== ContractStatus::Active) {
                throw LifecycleException::contractNotActive();
            }

            $allowed = array_intersect_key($data, array_flip(['end_date', 'salary_amount', 'salary_currency', 'file_reference', 'notes']));

            $end = array_key_exists('end_date', $allowed) ? $allowed['end_date'] : $locked->end_date?->toDateString();

            if ($end !== null && $end < $locked->start_date->toDateString()) {
                throw LifecycleException::contractInvalidDates();
            }

            $locked->update($allowed);

            return $locked->fresh();
        });
    }
}
