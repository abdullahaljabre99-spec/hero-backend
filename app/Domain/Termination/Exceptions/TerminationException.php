<?php

namespace App\Domain\Termination\Exceptions;

use Exception;

/**
 * Phase 13. One named factory per invariant actually enforced (LifecycleException
 * precedent). `$status` is the HTTP status for the API layer: 409 for
 * state/conflict problems, 422 for input that can never be valid.
 * `$blockers` carries the explicit reasons when closure/payment is blocked.
 */
class TerminationException extends Exception
{
    public $code;

    /**
     * @param  array<int, array{code: string, message: string}>  $blockers
     */
    public function __construct(string $message, string $code, public readonly int $status = 409, public readonly array $blockers = [])
    {
        parent::__construct($message);
        $this->code = $code;
    }

    public static function invalidTransition(string $from, string $to, string $what = 'termination case'): self
    {
        return new self(sprintf('Cannot transition the %s from "%s" to "%s".', $what, $from, $to), 'termination_invalid_transition');
    }

    public static function selfAction(): self
    {
        return new self('An employee cannot act on their own termination.', 'termination_self_action', 403);
    }

    public static function employeeNotActive(string $status): self
    {
        return new self(sprintf('The employee is not active (status "%s"), so a termination cannot be initiated.', $status), 'termination_employee_not_active');
    }

    public static function openCaseExists(): self
    {
        return new self('The employee already has an open termination case.', 'termination_open_case_exists');
    }

    public static function reasonInactive(): self
    {
        return new self('This termination reason is not active.', 'termination_reason_inactive', 422);
    }

    public static function invalidDates(): self
    {
        return new self('The effective date cannot be before the request date.', 'termination_invalid_dates', 422);
    }

    public static function clearanceNotStarted(): self
    {
        return new self('Clearance has not been started for this termination case.', 'termination_clearance_not_started');
    }

    public static function caseNotInSettlement(): self
    {
        return new self('The termination case must be in the settlement stage for this operation.', 'termination_not_in_settlement');
    }

    public static function caseClosed(): self
    {
        return new self('This termination case is closed and its records can no longer be changed.', 'termination_case_closed');
    }

    public static function clearanceItemInvalid(string $reason): self
    {
        return new self($reason, 'termination_clearance_item_invalid', 422);
    }

    public static function clearanceItemNotResolved(): self
    {
        return new self('This clearance item is not resolved, so it cannot be reopened.', 'termination_clearance_item_not_resolved');
    }

    public static function clearanceMissingDocument(string $documentType): self
    {
        return new self(sprintf('The employee has no active "%s" document on file, which this clearance item requires.', $documentType), 'termination_clearance_missing_document');
    }

    public static function conflictAlreadyResolved(): self
    {
        return new self('This open-request conflict has already been resolved.', 'termination_conflict_already_resolved');
    }

    public static function conflictStillOpen(): self
    {
        return new self('The request is still open in its own module; decide or cancel it there first, or acknowledge it instead.', 'termination_conflict_request_still_open');
    }

    public static function settlementMissing(): self
    {
        return new self('No final settlement has been calculated for this termination case yet.', 'settlement_missing');
    }

    public static function settlementNotRecalculable(string $status): self
    {
        return new self(sprintf('A settlement in status "%s" cannot be recalculated; return it for recalculation first.', $status), 'settlement_not_recalculable');
    }

    public static function settlementImmutable(): self
    {
        return new self('This settlement is closed/finalised and can no longer be changed. Use a formal correcting operation.', 'settlement_immutable');
    }

    public static function currencyUnresolved(): self
    {
        return new self('The employee has no salary currency, so the settlement currency cannot be determined.', 'settlement_currency_unresolved', 422);
    }

    public static function salaryWindowInvalid(string $reason): self
    {
        return new self($reason, 'settlement_salary_window_invalid', 422);
    }

    public static function payrollPeriodInProgress(string $label): self
    {
        return new self(
            sprintf('Payroll period "%s" contains this employee and is in review/approved. Return it to open or close it before continuing so the payroll impact is not lost.', $label),
            'termination_payroll_period_in_progress'
        );
    }

    public static function settlementAlreadyPaid(): self
    {
        return new self('The settlement has already been paid, so the termination can no longer be cancelled.', 'settlement_already_paid');
    }

    public static function effectiveDateNotReached(string $date): self
    {
        return new self(sprintf('The termination effective date (%s) has not been reached yet, so the termination cannot be closed.', $date), 'termination_effective_date_not_reached');
    }

    public static function settlementNotPaid(): self
    {
        return new self('The final settlement must be paid before the termination can be closed.', 'termination_settlement_not_paid');
    }

    public static function paymentReferenceRequired(): self
    {
        return new self('A payment reference is required to record the payment.', 'settlement_payment_reference_required', 422);
    }

    /**
     * @param  array<int, array{code: string, message: string}>  $blockers
     */
    public static function blocked(array $blockers): self
    {
        $messages = implode(' ', array_map(fn (array $b) => $b['message'], $blockers));

        return new self('Blocked: '.$messages, 'termination_blocked', 409, $blockers);
    }
}
