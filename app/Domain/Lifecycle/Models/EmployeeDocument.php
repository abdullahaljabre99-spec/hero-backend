<?php

namespace App\Domain\Lifecycle\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Employee\Models\Employee;
use App\Domain\Lifecycle\Enums\EmployeeDocumentStatus;
use Database\Factories\EmployeeDocumentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** docs/DATABASE.md §9. History preserved by replacement, never overwrite/delete (ADR-6). */
class EmployeeDocument extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<EmployeeDocumentFactory> */
    use HasFactory;

    protected static function newFactory()
    {
        return EmployeeDocumentFactory::new();
    }

    protected $fillable = [
        'company_id', 'employee_id', 'document_type_id', 'number', 'issue_date', 'expiry_date',
        'file_reference', 'status', 'notes', 'replaced_by_document_id', 'created_by_user_id',
    ];

    protected $casts = [
        'issue_date' => 'date',
        'expiry_date' => 'date',
        'status' => EmployeeDocumentStatus::class,
    ];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('employee_documents.company_id', $companyId);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function documentType(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class);
    }
}
