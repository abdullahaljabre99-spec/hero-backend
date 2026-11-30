<?php

namespace App\Application\Actions\FinancialRequest;

use App\Domain\Employee\Models\Employee;
use App\Domain\FinancialRequest\Enums\FinancialRequestStatus;
use App\Domain\FinancialRequest\Exceptions\FinancialRequestException;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\FinancialRequest\Models\FinancialRequestType;
use App\Domain\Payroll\Support\Money;

/** docs/DATABASE.md §32. Creates a request in Draft; eligibility is checked at submit time. */
class CreateFinancialRequestAction
{
    public function execute(
        Employee $employee,
        FinancialRequestType $type,
        string $amount,
        string $currency,
        string $reason,
        string $requestDate,
        int $installmentsCount,
        string $installmentAmount,
        string $firstInstallmentDate,
        ?string $attachmentPath,
        ?string $notes,
        int $requestedByUserId,
    ): FinancialRequest {
        if ($employee->company_id !== $type->company_id) {
            throw FinancialRequestException::crossCompanyMismatch();
        }

        if (! $type->is_active) {
            throw FinancialRequestException::inactiveType();
        }

        if ($installmentsCount < 1 || Money::compare($installmentAmount, 0) <= 0 || Money::compare($amount, 0) <= 0) {
            throw FinancialRequestException::invalidInstallmentPlan();
        }

        return FinancialRequest::create([
            'company_id' => $employee->company_id,
            'employee_id' => $employee->id,
            'financial_request_type_id' => $type->id,
            'amount' => Money::round($amount),
            'currency' => $currency,
            'reason' => $reason,
            'request_date' => $requestDate,
            'installments_count' => $installmentsCount,
            'installment_amount' => Money::round($installmentAmount),
            'first_installment_date' => $firstInstallmentDate,
            'attachment_path' => $attachmentPath,
            'notes' => $notes,
            'status' => FinancialRequestStatus::Draft,
            'requested_by_user_id' => $requestedByUserId,
        ])->fresh();
    }
}
