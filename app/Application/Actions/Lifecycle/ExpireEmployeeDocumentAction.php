<?php

namespace App\Application\Actions\Lifecycle;

use App\Domain\Lifecycle\Enums\EmployeeDocumentStatus;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use App\Domain\Lifecycle\Models\EmployeeDocument;
use Illuminate\Support\Facades\DB;

class ExpireEmployeeDocumentAction
{
    public function execute(EmployeeDocument $document): EmployeeDocument
    {
        return DB::transaction(function () use ($document) {
            $locked = EmployeeDocument::withoutGlobalScopes()
                ->where('company_id', $document->company_id)
                ->lockForUpdate()
                ->findOrFail($document->id);

            if ($locked->status !== EmployeeDocumentStatus::Active) {
                throw LifecycleException::documentNotActive();
            }

            if ($locked->expiry_date === null || $locked->expiry_date->toDateString() >= now()->toDateString()) {
                throw LifecycleException::documentNotExpirable();
            }

            $locked->update(['status' => EmployeeDocumentStatus::Expired->value]);

            return $locked->fresh();
        });
    }
}
