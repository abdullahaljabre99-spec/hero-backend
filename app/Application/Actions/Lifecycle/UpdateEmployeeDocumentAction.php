<?php

namespace App\Application\Actions\Lifecycle;

use App\Domain\Lifecycle\Enums\EmployeeDocumentStatus;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use App\Domain\Lifecycle\Models\EmployeeDocument;
use Illuminate\Support\Facades\DB;

/**
 * An active document may only have its file reference / notes amended. A
 * different number or date is a different document version: use Replace so
 * the previous record survives as history.
 */
class UpdateEmployeeDocumentAction
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(EmployeeDocument $document, array $data): EmployeeDocument
    {
        return DB::transaction(function () use ($document, $data) {
            $locked = EmployeeDocument::withoutGlobalScopes()
                ->where('company_id', $document->company_id)
                ->lockForUpdate()
                ->findOrFail($document->id);

            if ($locked->status !== EmployeeDocumentStatus::Active) {
                throw LifecycleException::documentNotActive();
            }

            $locked->update(array_intersect_key($data, array_flip(['file_reference', 'notes'])));

            return $locked->fresh();
        });
    }
}
