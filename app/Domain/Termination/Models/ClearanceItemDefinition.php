<?php

namespace App\Domain\Termination\Models;

use App\Domain\Termination\Concerns\ScopedToCompany;
use Illuminate\Database\Eloquent\Model;

/** Company-defined clearance checklist item (assets, documents, approvals, ...). */
class ClearanceItemDefinition extends Model
{
    use ScopedToCompany;

    protected $fillable = [
        'company_id', 'code', 'name', 'category', 'is_required',
        'required_document_type_id', 'default_responsible_user_id', 'is_active',
    ];

    protected $casts = ['is_required' => 'boolean', 'is_active' => 'boolean'];
}
