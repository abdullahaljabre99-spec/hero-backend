<?php

namespace App\Domain\FinancialRequest\Exceptions;

use Exception;

/** One named factory per invariant actually enforced (ADR-32/33/34 precedent). */
class FinancialRequestException extends Exception
{
    public $code;

    public function __construct(string $message, string $code)
    {
        parent::__construct($message);
        $this->code = $code;
    }

    public static function invalidTransition(string $from, string $to): self
    {
        return new self(sprintf('Cannot transition financial request from "%s" to "%s".', $from, $to), 'financial_request_invalid_transition');
    }

    public static function ineligible(array $reasons): self
    {
        return new self('This employee is not eligible for this financial request: '.implode('; ', $reasons), 'financial_request_ineligible');
    }

    public static function crossCompanyMismatch(): self
    {
        return new self('The employee and request type must belong to the same company.', 'financial_request_cross_company_mismatch');
    }

    public static function invalidInstallmentPlan(): self
    {
        return new self('Installments count and installment amount must be greater than zero.', 'financial_request_invalid_installment_plan');
    }

    public static function inactiveType(): self
    {
        return new self('This financial request type is not active.', 'financial_request_type_inactive');
    }

    public static function repaymentPlanLocked(): self
    {
        return new self(
            'Direct modification is blocked once repayment has started. Use the formal adjustment operation.',
            'repayment_plan_locked'
        );
    }

    public static function repaymentPlanNotActive(): self
    {
        return new self('The repayment plan is not active.', 'repayment_plan_not_active');
    }

    public static function noEligibleInstallments(): self
    {
        return new self('There are no unpaid installments left to adjust.', 'repayment_plan_no_eligible_installments');
    }
}
