<?php

namespace App\Application\Actions\FinancialRequest;

use App\Domain\FinancialRequest\Enums\FinancialRequestStatus;
use App\Domain\FinancialRequest\Enums\LiabilityStatus;
use App\Domain\FinancialRequest\Exceptions\FinancialRequestException;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\FinancialRequest\Models\Liability;
use Illuminate\Support\Facades\DB;

/**
 * docs/WORKFLOWS.md §12 "Disburse". Creates the traceable liability
 * (docs/MODULES.md §23) atomically with the status transition.
 */
class DisburseFinancialRequestAction
{
    /** @throws FinancialRequestException */
    public function execute(FinancialRequest $request, int $disbursedByUserId): FinancialRequest
    {
        return DB::transaction(function () use ($request, $disbursedByUserId) {
            /** @var FinancialRequest $locked */
            $locked = FinancialRequest::forCompany($request->company_id)->lockForUpdate()->findOrFail($request->id);

            $current = $locked->status instanceof FinancialRequestStatus ? $locked->status : FinancialRequestStatus::from($locked->status);

            if (! $current->canTransitionTo(FinancialRequestStatus::Disbursed)) {
                throw FinancialRequestException::invalidTransition($current->value, FinancialRequestStatus::Disbursed->value);
            }

            Liability::create([
                'company_id' => $locked->company_id,
                'employee_id' => $locked->employee_id,
                'source_type' => Liability::SOURCE_FINANCIAL_REQUEST,
                'source_id' => $locked->id,
                'original_amount' => $locked->amount,
                'paid_amount' => 0,
                'remaining_amount' => $locked->amount,
                'currency' => $locked->currency,
                'status' => LiabilityStatus::Active,
                'opened_at' => now()->toDateString(),
            ]);

            $locked->forceFill([
                'status' => FinancialRequestStatus::Disbursed,
                'disbursed_by_user_id' => $disbursedByUserId,
                'disbursed_at' => now(),
            ])->save();

            return $locked->fresh();
        });
    }
}
