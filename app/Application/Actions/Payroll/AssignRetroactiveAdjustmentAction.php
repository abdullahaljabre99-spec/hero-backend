<?php

namespace App\Application\Actions\Payroll;

use App\Domain\Payroll\Enums\RetroactiveAdjustmentStatus;
use App\Domain\Payroll\Exceptions\RetroactiveAdjustmentException;
use App\Domain\Payroll\Models\RetroactiveAdjustment;
use App\Domain\Payroll\Services\RetroactiveTargetResolver;
use Illuminate\Support\Facades\DB;

/**
 * ADR-29: pending -> assigned. Resolves the next open payroll period and
 * records it in target_open_period_id. Does not apply.
 */
class AssignRetroactiveAdjustmentAction
{
    public function __construct(
        private readonly RetroactiveTargetResolver $resolver,
    ) {}

    /**
     * @throws RetroactiveAdjustmentException
     */
    public function execute(RetroactiveAdjustment $adjustment): RetroactiveAdjustment
    {
        return DB::transaction(function () use ($adjustment) {
            /** @var RetroactiveAdjustment $locked */
            $locked = RetroactiveAdjustment::forCompany($adjustment->company_id)
                ->whereKey($adjustment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === RetroactiveAdjustmentStatus::Applied) {
                throw RetroactiveAdjustmentException::alreadyApplied();
            }

            if ($locked->status !== RetroactiveAdjustmentStatus::Pending) {
                throw RetroactiveAdjustmentException::invalidState('pending', $locked->status->value);
            }

            $original = $locked->originalPeriod()->firstOrFail();
            $target = $this->resolver->resolve($original);

            if ($target === null) {
                throw RetroactiveAdjustmentException::noEligibleOpenPeriod();
            }

            if ($target->company_id !== $locked->company_id) {
                throw RetroactiveAdjustmentException::crossCompanyMismatch();
            }

            $locked->forceFill([
                'target_open_period_id' => $target->id,
                'status' => RetroactiveAdjustmentStatus::Assigned,
            ])->save();

            return $locked->fresh();
        });
    }
}
