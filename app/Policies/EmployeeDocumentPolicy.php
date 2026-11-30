<?php

namespace App\Policies;

class EmployeeDocumentPolicy extends LifecyclePolicy
{
    protected function prefix(): string
    {
        return 'employee_documents';
    }
}
