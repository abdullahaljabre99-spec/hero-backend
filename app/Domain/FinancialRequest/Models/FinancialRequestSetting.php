<?php

namespace App\Domain\FinancialRequest\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use Database\Factories\FinancialRequestSettingFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** docs/MODULES.md §22: eligibility is company-policy driven (ADR-32). */
class FinancialRequestSetting extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<FinancialRequestSettingFactory> */
    use HasFactory;

    protected static function newFactory()
    {
        return FinancialRequestSettingFactory::new();
    }

    protected $fillable = [
        'company_id',
        'require_active_employment',
        'minimum_service_months',
        'minimum_amount',
        'maximum_amount',
        'currency',
        'block_if_active_liability',
        'max_open_requests',
    ];

    protected $casts = [
        'require_active_employment' => 'boolean',
        'block_if_active_liability' => 'boolean',
        'minimum_amount' => 'decimal:2',
        'maximum_amount' => 'decimal:2',
    ];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('financial_request_settings.company_id', $companyId);
    }
}
