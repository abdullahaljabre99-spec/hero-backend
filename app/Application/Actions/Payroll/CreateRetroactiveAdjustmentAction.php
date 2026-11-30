<?php

namespace App\Application\Actions\Payroll;

use App\Domain\Attendance\Models\AttendanceCorrectionRequest;
use App\Domain\Employee\Models\Employee;
use App\Domain\Payroll\Enums\PayrollPeriodStatus;
use App\Domain\Payroll\Enums\RetroactiveAdjustmentStatus;
use App\Domain\Payroll\Exceptions\PayrollValidationException;
use App\Domain\Payroll\Exceptions\RetroactiveAdjustmentException;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\RetroactiveAdjustment;
use App\Domain\Payroll\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * docs/WORKFLOWS.md §22 / ARCHITECTURE "retroactive adjustment creation
 * is transactional". Creates the adjustment (pending), then — in the same
 * transaction — tries to assign it to the next open period and apply it.
 * If no open period exists yet it stays `pending` (retry via the assign
 * endpoint). If applying fails only because of a missing exchange rate,
 * the adjustment stays `assigned` and can be re-applied after the rate is
 * configured; nothing is lost and nothing is applied twice.
 */
class CreateRetroactiveAdjustmentAction
{
    public const SOURCE_ATTENDANCE_CORRECTION = 'attendance_correction';

    public function __construct(
        private readonly AssignRetroactiveAdjustmentAction $assignAction,
        private readonly ApplyRetroactiveAdjustmentAction $applyAction,
    ) {}

    /**
     * @throws RetroactiveAdjustmentException
     */
    public function execute(
        Employee $employee,
        PayrollPeriod $originalPeriod,
        string $amount,
        string $direction,
        string $currency,
        string $explanation,
        string $sourceType,
        ?int $sourceId,
        int $createdByUserId,
    ): RetroactiveAdjustment {
        if (! in_array($direction, RetroactiveAdjustment::DIRECTIONS, true)) {
            throw RetroactiveAdjustmentException::invalidDirection();
        }

        if (! is_numeric($amount) || Money::compare($amount, 0) <= 0) {
            throw RetroactiveAdjustmentException::invalidAmount();
        }

        if ($employee->company_id !== $originalPeriod->company_id) {
            throw RetroactiveAdjustmentException::crossCompanyMismatch();
        }

        if ($originalPeriod->status !== PayrollPeriodStatus::Closed) {
            throw RetroactiveAdjustmentException::originalPeriodNotClosed();
        }

        $sourceType = trim($sourceType);
        if ($sourceType === '') {
            throw RetroactiveAdjustmentException::invalidSourceReference('A source type is required.');
        }

        $this->assertSourceReference($employee, $sourceType, $sourceId);

        $adjustment = DB::transaction(function () use ($employee, $originalPeriod, $amount, $direction, $currency, $explanation, $sourceType, $sourceId, $createdByUserId) {
            if ($sourceId !== null && RetroactiveAdjustment::forCompany($employee->company_id)
                ->where('employee_id', $employee->id)
                ->where('source_type', $sourceType)
                ->where('source_id', $sourceId)
                ->lockForUpdate()
                ->exists()) {
                throw RetroactiveAdjustmentException::duplicateSource();
            }

            return RetroactiveAdjustment::create([
                'company_id' => $employee->company_id,
                'employee_id' => $employee->id,
                'original_period_id' => $originalPeriod->id,
                'target_open_period_id' => null,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'amount' => Money::round($amount),
                'direction' => $direction,
                'currency' => $currency,
                'explanation' => $explanation,
                'status' => RetroactiveAdjustmentStatus::Pending,
                'created_by_user_id' => $createdByUserId,
                'applied_at' => null,
            ])->fresh();
        });

        // Assign + apply when an open period exists. Each step is its own
        // atomic unit, so a failure later leaves the adjustment in the
        // last consistent state instead of losing it.
        try {
            $adjustment = $this->assignAction->execute($adjustment);
        } catch (RetroactiveAdjustmentException $e) {
            if ($e->code === 'retroactive_no_eligible_open_period') {
                return $adjustment;
            }
            throw $e;
        }

        try {
            return $this->applyAction->execute($adjustment);
        } catch (PayrollValidationException) {
            return $adjustment->fresh();
        }
    }

    private function assertSourceReference(Employee $employee, string $sourceType, ?int $sourceId): void
    {
        if ($sourceType === self::SOURCE_ATTENDANCE_CORRECTION) {
            if ($sourceId === null) {
                throw RetroactiveAdjustmentException::invalidSourceReference('An attendance correction source requires a source_id.');
            }

            $exists = AttendanceCorrectionRequest::withoutGlobalScopes()
                ->where('company_id', $employee->company_id)
                ->whereKey($sourceId)
                ->where('employee_id', $employee->id)
                ->exists();

            if (! $exists) {
                throw RetroactiveAdjustmentException::invalidSourceReference('The referenced attendance correction does not exist for this employee and company.');
            }
        }
    }
}
