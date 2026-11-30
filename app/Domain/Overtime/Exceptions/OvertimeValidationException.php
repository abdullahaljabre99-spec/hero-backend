<?php

namespace App\Domain\Overtime\Exceptions;

use Exception;

/**
 * docs/CLAUDE.md §57 "Error Handling": errors must be meaningful,
 * carrying a machine-readable $code alongside a specific human message
 * rather than a generic "Invalid Request". Mirrors
 * App\Domain\Leave\Exceptions\LeaveValidationException's exact shape.
 */
class OvertimeValidationException extends Exception
{
    public $code;

    public function __construct(string $message, string $code = 'overtime_validation_failed')
    {
        parent::__construct($message);

        $this->code = $code;
    }

    public static function employeeNotActive(): self
    {
        return new self(
            'The employee is not active and cannot be assigned overtime.',
            'employee_not_active'
        );
    }

    public static function invalidTimeRange(): self
    {
        return new self(
            'The overtime end time must be after the start time.',
            'invalid_overtime_time_range'
        );
    }

    public static function conflictsWithApprovedLeave(): self
    {
        return new self(
            'This overtime assignment conflicts with an approved leave request for the employee on this date. '
            .'A review-needed conflict has been recorded and must be resolved before approval.',
            'overtime_conflicts_with_approved_leave'
        );
    }

    /**
     * docs/CLAUDE.md §57's own worked example error message, used
     * verbatim per the specification.
     */
    public static function attendanceEvidenceMissing(): self
    {
        return new self(
            'Overtime cannot be approved because attendance evidence is missing.',
            'overtime_attendance_evidence_missing'
        );
    }

    public static function assignmentNotApproved(): self
    {
        return new self(
            'Actual overtime cannot be calculated until the assignment has been approved by HR.',
            'overtime_assignment_not_approved'
        );
    }

    public static function exceedsMaximumOvertimeMinutes(int $maximum): self
    {
        return new self(
            sprintf('Approved overtime minutes cannot exceed the configured maximum of %d minute(s).', $maximum),
            'overtime_exceeds_maximum_minutes'
        );
    }

    public static function belowMinimumOvertimeMinutes(int $minimum): self
    {
        return new self(
            sprintf(
                'Observed overtime of less than %d minute(s) does not meet the minimum threshold for approval.',
                $minimum
            ),
            'overtime_below_minimum_minutes'
        );
    }

    public static function decisionReasonRequired(): self
    {
        return new self(
            'A reason is required for this decision.',
            'overtime_decision_reason_required'
        );
    }
}
