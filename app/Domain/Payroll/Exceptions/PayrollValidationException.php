<?php

namespace App\Domain\Payroll\Exceptions;

use Exception;

/**
 * Mirrors App\Domain\Overtime\Exceptions\OvertimeValidationException's
 * shape exactly (docs/CLAUDE.md §57 "Error Handling").
 */
class PayrollValidationException extends Exception
{
    public $code;

    public function __construct(string $message, string $code = 'payroll_validation_failed')
    {
        parent::__construct($message);

        $this->code = $code;
    }

    public static function periodAlreadyExists(): self
    {
        return new self('A payroll period already exists for this company covering these dates.', 'payroll_period_already_exists');
    }

    public static function invalidDateRange(): self
    {
        return new self('The payroll period end date must be on or after the start date.', 'invalid_payroll_period_range');
    }

    public static function noEligibleEmployees(): self
    {
        return new self('No active employees were found to include in this payroll period.', 'payroll_no_eligible_employees');
    }

    public static function blockingWarningsPresent(): self
    {
        return new self(
            'This payroll period has one or more blocking warnings that must be resolved before final approval.',
            'payroll_blocking_warnings_present'
        );
    }

    public static function reasonRequired(): self
    {
        return new self('A reason is required for this action.', 'payroll_reason_required');
    }

    public static function componentCodeAlreadyExists(): self
    {
        return new self('A payroll component with this code already exists for this company.', 'payroll_component_code_exists');
    }

    public static function invalidComponentAmount(): self
    {
        return new self(
            'A fixed component requires a fixed_amount, and a percentage component requires a percentage_value.',
            'payroll_invalid_component_amount'
        );
    }

    public static function exchangeRateNotFound(string $source, string $target): self
    {
        return new self(
            sprintf('No exchange rate is configured from %s to %s for this company.', $source, $target),
            'payroll_exchange_rate_not_found'
        );
    }

    public static function calculationNotYetRun(): self
    {
        return new self(
            'This payroll period has not been calculated yet.',
            'payroll_calculation_not_yet_run'
        );
    }
}
