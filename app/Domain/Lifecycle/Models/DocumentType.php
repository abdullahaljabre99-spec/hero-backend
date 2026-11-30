<?php

namespace App\Domain\Lifecycle\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use Database\Factories\DocumentTypeFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** docs/DATABASE.md §9: company-configurable document catalogue. */
class DocumentType extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<DocumentTypeFactory> */
    use HasFactory;

    protected static function newFactory()
    {
        return DocumentTypeFactory::new();
    }

    protected $fillable = ['company_id', 'code', 'name', 'requires_expiry_date', 'expiry_warning_days', 'is_active'];

    protected $casts = [
        'requires_expiry_date' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('document_types.company_id', $companyId);
    }
}
