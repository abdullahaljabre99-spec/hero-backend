<?php

namespace App\Domain\Leave\Services;

use App\Domain\Leave\Exceptions\LeaveValidationException;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * docs/WORKFLOWS.md §137-147 "Leave request validation before submission":
 * employee active, leave type eligibility, balance availability, valid
 * dates, conflict with existing requests/approved leave, required
 * attachment, company policy blockers.
 *
 * Employee-active / probation-eligibility checks read `employees` directly
 * (via query builder, not the Employee Eloquent model, whose exact
 * constructor/casts weren't re-verified in this chat — the same
 * `Rule::exists()`-over-guessed-class discipline Phase 5 already established
 * for cross-company validation).
 */
class LeaveEligibilityService
{
    public function __construct(
        private readonly LeaveWorkingDaysCalculator $workingDaysCalculator,
    ) {}

    /**
     * @throws LeaveValidationException
     */
    public function assertEligible(
        int $companyId,
        int $employeeId,
        LeaveType $leaveType,
        Carbon $startDate,
        Carbon $endDate,
        bool $halfDayStart,
        bool $halfDayEnd,
        ?string $attachmentPath,
        float $availableBalance,
        float $numberOfDays,
        string $requestUnit = 'days',
        ?string $startTime = null,
        ?string $endTime = null,
        ?int $excludeLeaveRequestId = null,
    ): void {
        $this->assertEmployeeActive($companyId, $employeeId);

        if (! $leaveType->isActive()) {
            throw LeaveValidationException::typeNotEligible();
        }

        if ($endDate->lt($startDate)) {
            throw LeaveValidationException::invalidDateRange();
        }

        if (($halfDayStart || $halfDayEnd) && ! $leaveType->half_day_allowed) {
            throw LeaveValidationException::halfDayNotAllowed();
        }

        if ($requestUnit === 'hours') {
            if (! $leaveType->hourly_allowed) {
                throw LeaveValidationException::hourlyNotAllowed();
            }
            if ($startDate->toDateString() !== $endDate->toDateString()
                || $halfDayStart || $halfDayEnd
                || $startTime === null || $endTime === null
                || $endTime <= $startTime) {
                throw LeaveValidationException::invalidHourlyPeriod();
            }
        }

        if ($this->employeeOnProbation($companyId, $employeeId) && ! $leaveType->allowed_during_probation) {
            throw LeaveValidationException::notEligibleDuringProbation();
        }

        $categories = $leaveType->eligible_employee_categories;
        if (is_array($categories) && $categories !== []) {
            $employeeCategory = DB::table('employees')
                ->where('company_id', $companyId)
                ->where('id', $employeeId)
                ->value('employee_category');
            if ($employeeCategory === null
                || ! in_array(mb_strtolower(trim((string) $employeeCategory)), array_map(
                    fn ($category) => mb_strtolower(trim((string) $category)),
                    $categories,
                ), true)) {
                throw LeaveValidationException::typeNotEligible();
            }
        }

        if ($leaveType->attachment_required && empty($attachmentPath)) {
            throw LeaveValidationException::attachmentRequired();
        }

        if ($numberOfDays < (float) $leaveType->minimum_request_days) {
            throw LeaveValidationException::belowMinimumDays((float) $leaveType->minimum_request_days);
        }

        if ($leaveType->maximum_request_days !== null && $numberOfDays > (float) $leaveType->maximum_request_days) {
            throw LeaveValidationException::aboveMaximumDays((float) $leaveType->maximum_request_days);
        }

        if ($leaveType->deducts_balance && $numberOfDays > $availableBalance) {
            throw LeaveValidationException::insufficientBalance($availableBalance, $numberOfDays);
        }

        if ($this->hasOverlap($companyId, $employeeId, $startDate, $endDate, $excludeLeaveRequestId, $requestUnit, $startTime, $endTime)) {
            throw LeaveValidationException::conflictingPeriod();
        }
    }

    /**
     * DATABASE.md §6 documents "employment status" only conceptually, without
     * naming the column. `status` and `employment_status` are the two
     * plausible names; this checks both defensively (same resilience pattern
     * as DatabaseHolidayLookup) rather than hard-assuming one and risking a
     * fatal "column not found" on every leave submission.
     */
    private function assertEmployeeActive(int $companyId, int $employeeId): void
    {
        $statusColumn = collect(['status', 'employment_status'])
            ->first(fn ($column) => Schema::hasColumn('employees', $column));

        $exists = DB::table('employees')->where('company_id', $companyId)->where('id', $employeeId)->exists();

        if (! $exists) {
            throw LeaveValidationException::employeeNotActive();
        }

        if ($statusColumn === null) {
            // Column name genuinely unknown — employee existence + company
            // match already verified above; do not fabricate a status check.
            return;
        }

        $isActive = DB::table('employees')
            ->where('company_id', $companyId)
            ->where('id', $employeeId)
            ->where(function ($query) use ($statusColumn) {
                $query->whereNull($statusColumn)->orWhereNotIn($statusColumn, ['terminated', 'resigned', 'suspended', 'inactive']);
            })
            ->exists();

        if (! $isActive) {
            throw LeaveValidationException::employeeNotActive();
        }
    }

    private function employeeOnProbation(int $companyId, int $employeeId): bool
    {
        $row = DB::table('employees')
            ->where('company_id', $companyId)
            ->where('id', $employeeId)
            ->first(['probation_end_date']);

        if (! $row || empty($row->probation_end_date)) {
            return false;
        }

        return Carbon::parse($row->probation_end_date)->isFuture();
    }

    private function hasOverlap(
        int $companyId,
        int $employeeId,
        Carbon $startDate,
        Carbon $endDate,
        ?int $excludeLeaveRequestId,
        string $requestUnit,
        ?string $startTime,
        ?string $endTime,
    ): bool {
        return LeaveRequest::forCompany($companyId)
            ->where('employee_id', $employeeId)
            ->whereIn('status', ['pending', 'returned', 'approved'])
            ->when($excludeLeaveRequestId, fn ($q) => $q->where('id', '!=', $excludeLeaveRequestId))
            ->where('start_date', '<=', $endDate->toDateString())
            ->where('end_date', '>=', $startDate->toDateString())
            ->when($requestUnit === 'hours', fn ($query) => $query->where(function ($overlap) use ($startTime, $endTime) {
                $overlap->where('request_unit', '!=', 'hours')
                    ->orWhereNull('request_unit')
                    ->orWhere(function ($hours) use ($startTime, $endTime) {
                        $hours->where('start_time', '<', $endTime)
                            ->where('end_time', '>', $startTime);
                    });
            }))
            ->exists();
    }

    public function computeNumberOfDays(int $companyId, int $employeeId, Carbon $startDate, Carbon $endDate, bool $halfDayStart, bool $halfDayEnd): float
    {
        return $this->workingDaysCalculator->calculate($companyId, $employeeId, $startDate, $endDate, $halfDayStart, $halfDayEnd);
    }
}
