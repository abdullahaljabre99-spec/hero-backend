<?php

namespace App\Application\Actions\Lifecycle;

use App\Domain\Lifecycle\Enums\ContractStatus;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use App\Domain\Lifecycle\Models\Contract;
use Illuminate\Support\Facades\DB;

/** Marks one active contract whose end date has passed as expired (never deletes it). */
class ExpireContractAction
{
    public function execute(Contract $contract): Contract
    {
        return DB::transaction(function () use ($contract) {
            $locked = Contract::withoutGlobalScopes()
                ->where('company_id', $contract->company_id)
                ->lockForUpdate()
                ->findOrFail($contract->id);

            if ($locked->status !== ContractStatus::Active) {
                throw LifecycleException::contractNotActive();
            }

            if ($locked->end_date === null || $locked->end_date->toDateString() >= now()->toDateString()) {
                throw LifecycleException::contractNotExpirable();
            }

            $locked->update(['status' => ContractStatus::Expired->value]);

            return $locked->fresh();
        });
    }
}
