<?php

namespace App\Policies;

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;

/** Catalogue configuration: a single `manage` permission; read needs view or manage of documents. */
class DocumentTypePolicy extends LifecyclePolicy
{
    protected function prefix(): string
    {
        return 'document_types';
    }

    public function viewAny(User $user, Company $company): bool
    {
        return $this->allows($user, $company->id, 'manage')
            || $this->canManagePayroll($user, $company->id, 'employee_documents.view')
            || $this->canManagePayroll($user, $company->id, 'employee_documents.manage');
    }

    public function view(User $user, Model $record): bool
    {
        return $this->allows($user, $record->company_id, 'manage')
            || $this->canManagePayroll($user, $record->company_id, 'employee_documents.view')
            || $this->canManagePayroll($user, $record->company_id, 'employee_documents.manage');
    }
}
