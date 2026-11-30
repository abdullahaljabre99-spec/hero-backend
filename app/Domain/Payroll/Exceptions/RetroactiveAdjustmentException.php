<?php

namespace App\Domain\Payroll\Exceptions;

use Exception;

/**
 * Phase 10 (ADR-29). One named factory per invariant actually enforced —
 * no speculative error codes. Same shape as PayrollValidationException.
 */
class RetroactiveAdjustmentException extends Exception
{
    public $code;

    public function __construct(string $message, string $code = 'retroactive_adjustment_invalid')
    {
        parent::__construct($message);

        $this->code = $code;
    }

    public static function originalPeriodNotClosed(): self
    {
        return new self(
            'A retroactive adjustment can only correct a closed payroll period. Open periods are corrected through normal recalculation.',
            'retroactive_original_period_not_closed'
        );
    }

    public static function noEligibleOpenPeriod(): self
    {
        return new self(
            'No open payroll period exists after the original period for this company. The adjustment stays pending until one is opened.',
            'retroactive_no_eligible_open_period'
        );
    }

    public static function crossCompanyMismatch(): self
    {
        return new self(
            'The employee, original period, and target period must all belong to the same company.',
            'retroactive_cross_company_mismatch'
        );
    }

    public static function invalidDirection(): self
    {
        return new self('The direction must be either "addition" or "deduction".', 'retroactive_invalid_direction');
    }

    public static function invalidAmount(): self
    {
        return new self('The amount must be a number greater than zero.', 'retroactive_invalid_amount');
    }

    public static function invalidSourceReference(string $reason = 'The source reference is invalid.'): self
    {
        return new self($reason, 'retroactive_invalid_source_reference');
    }

    public static function duplicateSource(): self
    {
        return new self(
            'A retroactive adjustment already exists for this source operation.',
            'retroactive_duplicate_source'
        );
    }

    public static function alreadyApplied(): self
    {
        return new self(
            'This retroactive adjustment has already been applied to a payroll and cannot be applied again.',
            'retroactive_already_applied'
        );
    }

    public static function invalidState(string $expected, string $actual): self
    {
        return new self(
            sprintf('This action requires the adjustment to be "%s", but it is "%s".', $expected, $actual),
            'retroactive_invalid_state'
        );
    }

    public static function targetPeriodNotOpen(): self
    {
        return new self(
            'The target payroll period is no longer open (in review, approved, or closed), so the adjustment cannot be applied to it.',
            'retroactive_target_period_not_open'
        );
    }
}
