<?php

namespace App\Domain\FinancialRequest\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use Database\Factories\FinancialRequestTypeFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** docs/DATABASE.md §31: company-configurable, open, not a closed enum. */
class FinancialRequestType extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<FinancialRequestTypeFactory> */
    use HasFactory;

    protected static function newFactory()
    {
        return FinancialRequestTypeFactory::new();
    }

    protected $fillable = ['company_id', 'code', 'name', 'description', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('financial_request_types.company_id', $companyId);
    }
}
