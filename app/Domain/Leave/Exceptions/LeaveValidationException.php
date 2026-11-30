<?php

namespace App\Domain\Leave\Exceptions;

use Exception;

/**
 * docs/WORKFLOWS.md §28: "Avoid generic messages when the cause is known" —
 * carries a machine-readable $code alongside the human message so the HTTP
 * layer can return specific, actionable error responses (e.g.
 * "insufficient leave balance", "conflicting leave period") rather than a
 * generic 422/500.
 */
class LeaveValidationException extends Exception
{
    /**
     * Exception already defines $code as a protected property without a type.
     * Expose the same property publicly so the Leave layer and API handlers
     * can access the machine-readable business error code without changing
     * the standard Exception contract.
     */
    public $code;

    public function __construct(
        string $message,
        string $code = 'leave_validation_failed',
    ) {
        parent::__construct($message);

        $this->code = $code;
    }

    public static function employeeNotActive(): self
    {
        return new self(
            'The employee is not active and cannot submit a leave request.',
            'employee_not_active'
        );
    }

    public static function typeNotEligible(): self
    {
        return new self(
            'The employee is not eligible for this leave type.',
            'leave_type_not_eligible'
        );
    }

    public static function insufficientBalance(float $available, float $requested): self
    {
        return new self(
            sprintf(
                'Insufficient leave balance: %.2f day(s) available, %.2f requested.',
                $available,
                $requested
            ),
            'insufficient_leave_balance'
        );
    }

    public static function invalidDateRange(): self
    {
        return new self(
            'The leave end date must be on or after the start date.',
            'invalid_leave_date_range'
        );
    }

    public static function conflictingPeriod(): self
    {
        return new self(
            'This period overlaps an existing pending or approved leave request.',
            'conflicting_leave_period'
        );
    }

    public static function attachmentRequired(): self
    {
        return new self(
            'This leave type requires a supporting attachment.',
            'missing_mandatory_attachment'
        );
    }

    public static function belowMinimumDays(float $minimum): self
    {
        return new self(
            sprintf(
                'This leave type requires at least %.2f day(s) per request.',
                $minimum
            ),
            'below_minimum_leave_days'
        );
    }

    public static function aboveMaximumDays(float $maximum): self
    {
        return new self(
            sprintf(
                'This leave type allows at most %.2f day(s) per request.',
                $maximum
            ),
            'above_maximum_leave_days'
        );
    }

    public static function invalidAttachment(): self
    {
        return new self(
            'The attachment is not a valid upload of yours; upload the document first and reference it by attachment_id.',
            'invalid_attachment'
        );
    }

    public static function resubmitChangesBalance(): self
    {
        return new self(
            'A returned request can only be corrected without changing its number of working days or balance year; cancel it and submit a new request instead.',
            'resubmit_changes_balance'
        );
    }

    public static function halfDayNotAllowed(): self
    {
        return new self(
            'This leave type does not allow half-day requests.',
            'half_day_not_allowed'
        );
    }

    public static function hourlyNotAllowed(): self
    {
        return new self(
            'This leave type does not allow hourly requests.',
            'hourly_leave_not_allowed'
        );
    }

    public static function invalidHourlyPeriod(): self
    {
        return new self(
            'An hourly leave must be on one date and have an end time after its start time.',
            'invalid_hourly_leave_period'
        );
    }

    public static function notEligibleDuringProbation(): self
    {
        return new self(
            'This leave type is not available during probation.',
            'not_eligible_during_probation'
        );
    }
}
