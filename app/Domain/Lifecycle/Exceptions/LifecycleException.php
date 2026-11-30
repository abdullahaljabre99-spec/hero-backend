<?php

namespace App\Domain\Lifecycle\Exceptions;

use Exception;

/**
 * Phase 12. One named factory per invariant actually enforced (ADR-32/33/34
 * precedent). `$status` is the HTTP status the API layer should use:
 * 409 for state/conflict problems, 422 for input that can never be valid.
 */
class LifecycleException extends Exception
{
    public $code;

    public function __construct(string $message, string $code, public readonly int $status = 409)
    {
        parent::__construct($message);
        $this->code = $code;
    }

    public static function invalidTransition(string $from, string $to): self
    {
        return new self(sprintf('Cannot transition from "%s" to "%s".', $from, $to), 'lifecycle_invalid_transition');
    }

    public static function notApproved(): self
    {
        return new self('This operation must be approved before it can be executed.', 'lifecycle_not_approved');
    }

    public static function alreadyExecuted(): self
    {
        return new self('This operation has already been executed and cannot be executed again.', 'lifecycle_already_executed');
    }

    public static function effectiveDateNotReached(string $date): self
    {
        return new self(sprintf('The effective date (%s) has not been reached yet, so the operation cannot be executed.', $date), 'lifecycle_effective_date_not_reached');
    }

    public static function crossCompanyMismatch(): self
    {
        return new self('All referenced records must belong to the same company.', 'lifecycle_cross_company_mismatch', 422);
    }

    public static function employeeNotActive(): self
    {
        return new self('The employee is not active.', 'lifecycle_employee_not_active');
    }

    public static function payrollPeriodInProgress(string $label): self
    {
        return new self(
            sprintf('Payroll period "%s" overlaps the effective date and is in review/approved. Return it to open (or close it) before executing so the payroll impact is not lost.', $label),
            'lifecycle_payroll_period_in_progress'
        );
    }

    public static function payrollImpactFailed(string $reason): self
    {
        return new self('The payroll impact could not be calculated: '.$reason, 'lifecycle_payroll_impact_failed', 422);
    }

    // Contracts

    public static function contractInvalidDates(): self
    {
        return new self('The contract end date cannot be before its start date.', 'contract_invalid_dates', 422);
    }

    public static function contractOverlap(): self
    {
        return new self('The employee already has an active contract overlapping these dates. Replace it explicitly instead of creating an overlapping one.', 'contract_overlap');
    }

    public static function contractNotActive(): self
    {
        return new self('Only an active contract can be modified or replaced; expired and replaced contracts are history.', 'contract_not_active');
    }

    public static function contractNotExpirable(): self
    {
        return new self('A contract can only be expired after its end date has passed.', 'contract_not_expirable');
    }

    // Documents

    public static function documentTypeInactive(): self
    {
        return new self('This document type is not active.', 'document_type_inactive');
    }

    public static function documentExpiryRequired(): self
    {
        return new self('This document type requires an expiry date.', 'document_expiry_required', 422);
    }

    public static function documentInvalidDates(): self
    {
        return new self('The expiry date cannot be before the issue date.', 'document_invalid_dates', 422);
    }

    public static function documentNotActive(): self
    {
        return new self('Only an active document can be modified or replaced; expired and replaced documents are history.', 'document_not_active');
    }

    public static function documentNotExpirable(): self
    {
        return new self('A document can only be expired after its expiry date has passed.', 'document_not_expirable');
    }

    // Probation

    public static function probationInvalidDates(): self
    {
        return new self('The probation end date must be after its start date.', 'probation_invalid_dates', 422);
    }

    public static function probationEndRequired(): self
    {
        return new self('Provide a probation end date, or configure a default probation duration in the company lifecycle settings.', 'probation_end_required', 422);
    }

    public static function probationAlreadyActive(): self
    {
        return new self('The employee already has an active probation period.', 'probation_already_active');
    }

    public static function probationNotActive(): self
    {
        return new self('This probation period is no longer active.', 'probation_not_active');
    }

    public static function probationTerminationNotAllowed(): self
    {
        return new self('Termination during probation is disabled by this company\'s policy.', 'probation_termination_not_allowed');
    }

    // Salary changes / promotions

    public static function noTargets(): self
    {
        return new self('No eligible employee was selected for this operation.', 'salary_change_no_targets', 422);
    }

    public static function invalidSalaryInput(string $reason): self
    {
        return new self($reason, 'salary_change_invalid_input', 422);
    }

    public static function employeeWithoutSalary(int $employeeId): self
    {
        return new self(sprintf('Employee %d has no base salary configured, so a salary cannot be changed relative to it.', $employeeId), 'salary_change_employee_without_salary', 422);
    }

    public static function duplicateOpenOperation(int $employeeId): self
    {
        return new self(sprintf('Employee %d already has an open salary-affecting operation with the same effective date.', $employeeId), 'lifecycle_duplicate_open_operation');
    }

    /**
     * @param  array<int, int>  $employeeIds
     */
    public static function salaryChangedSinceRequest(array $employeeIds): self
    {
        return new self(
            sprintf('The salary changed after this request was created for employee(s) %s. Cancel it and create a new request.', implode(', ', $employeeIds)),
            'lifecycle_salary_changed_since_request'
        );
    }

    public static function outOfOrderExecution(int $employeeId): self
    {
        return new self(
            sprintf('Employee %d already has an executed salary change with a later effective date; executing this one would rewrite history.', $employeeId),
            'lifecycle_out_of_order_execution'
        );
    }

    public static function promotionInvalid(string $reason): self
    {
        return new self($reason, 'promotion_invalid', 422);
    }

    public static function employeeJobChanged(): self
    {
        return new self('The employee\'s job changed after this promotion was requested. Cancel it and create a new one.', 'promotion_employee_job_changed');
    }

    public static function organizationHistoryOutOfOrder(int $employeeId): self
    {
        return new self(
            sprintf('Employee %d already has an organizational change with a later effective date; recording an earlier one would rewrite history.', $employeeId),
            'lifecycle_organization_history_out_of_order'
        );
    }

    // Transfers

    public static function transferNoChanges(): self
    {
        return new self('At least one organizational field must change for a transfer.', 'transfer_no_changes', 422);
    }

    public static function transferSelfManager(): self
    {
        return new self('An employee cannot be their own manager.', 'transfer_self_manager', 422);
    }

    public static function transferManagerCycle(): self
    {
        return new self('This manager assignment would create a circular reporting chain.', 'transfer_manager_cycle', 422);
    }

    public static function transferEmployeeChanged(string $field): self
    {
        return new self(
            sprintf('The employee\'s %s changed after this transfer was requested. Cancel it and create a new one.', $field),
            'transfer_employee_changed'
        );
    }
}
