<?php

namespace App\Domain\HrService\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\HrService\Enums\AttachmentPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ServiceCatalogItem extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'code', 'name', 'description', 'fields_schema', 'attachment_policy',
        'responsible_department_id', 'sla_hours', 'workflow_definition_id', 'is_active', 'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'fields_schema' => 'array',
            'attachment_policy' => AttachmentPolicy::class,
            'sla_hours' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where($this->getTable().'.company_id', $companyId);
    }

    public function requests(): HasMany
    {
        return $this->hasMany(ServiceRequest::class);
    }
}
