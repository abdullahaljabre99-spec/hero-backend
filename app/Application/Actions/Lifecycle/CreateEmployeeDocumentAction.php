<?php

namespace App\Application\Actions\Lifecycle;

use App\Domain\Employee\Models\Employee;
use App\Domain\Lifecycle\Enums\EmployeeDocumentStatus;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use App\Domain\Lifecycle\Models\DocumentType;
use App\Domain\Lifecycle\Models\EmployeeDocument;

/**
 * Records an employee document against a company-configured document type.
 * `file_reference` is a plain reference string, like attachment_path in the
 * other modules; no storage layer is introduced here.
 */
class CreateEmployeeDocumentAction
{
    /**
     * @param  array{number?: ?string, issue_date?: ?string, expiry_date?: ?string, file_reference?: ?string, notes?: ?string}  $data
     *
     * @throws LifecycleException
     */
    public function execute(Employee $employee, DocumentType $type, array $data, ?int $userId): EmployeeDocument
    {
        if ($type->company_id !== $employee->company_id) {
            throw LifecycleException::crossCompanyMismatch();
        }

        if (! $type->is_active) {
            throw LifecycleException::documentTypeInactive();
        }

        $issue = $data['issue_date'] ?? null;
        $expiry = $data['expiry_date'] ?? null;

        if ($type->requires_expiry_date && $expiry === null) {
            throw LifecycleException::documentExpiryRequired();
        }

        if ($issue !== null && $expiry !== null && $expiry < $issue) {
            throw LifecycleException::documentInvalidDates();
        }

        return EmployeeDocument::create([
            'company_id' => $employee->company_id,
            'employee_id' => $employee->id,
            'document_type_id' => $type->id,
            'number' => $data['number'] ?? null,
            'issue_date' => $issue,
            'expiry_date' => $expiry,
            'file_reference' => $data['file_reference'] ?? null,
            'status' => EmployeeDocumentStatus::Active->value,
            'notes' => $data['notes'] ?? null,
            'created_by_user_id' => $userId,
        ])->fresh();
    }
}
