<?php

namespace App\Application\Actions\Lifecycle;

use App\Domain\Employee\Models\Employee;
use App\Domain\Lifecycle\Enums\EmployeeDocumentStatus;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use App\Domain\Lifecycle\Models\DocumentType;
use App\Domain\Lifecycle\Models\EmployeeDocument;
use Illuminate\Support\Facades\DB;

/** Issues a new version of a document; the old row is kept as `replaced`. */
class ReplaceEmployeeDocumentAction
{
    public function __construct(private readonly CreateEmployeeDocumentAction $createDocument) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(EmployeeDocument $document, array $data, ?int $userId): EmployeeDocument
    {
        return DB::transaction(function () use ($document, $data, $userId) {
            $old = EmployeeDocument::withoutGlobalScopes()
                ->where('company_id', $document->company_id)
                ->lockForUpdate()
                ->findOrFail($document->id);

            if ($old->status !== EmployeeDocumentStatus::Active) {
                throw LifecycleException::documentNotActive();
            }

            $employee = Employee::withoutGlobalScopes()->where('company_id', $old->company_id)->findOrFail($old->employee_id);
            $type = DocumentType::withoutGlobalScopes()->where('company_id', $old->company_id)->findOrFail($old->document_type_id);

            $new = $this->createDocument->execute($employee, $type, $data, $userId);

            $old->update([
                'status' => EmployeeDocumentStatus::Replaced->value,
                'replaced_by_document_id' => $new->id,
            ]);

            return $new;
        });
    }
}
