<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use Database\Factories\ExchangeRateFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * docs/DATABASE.md §30 / docs/DECISIONS.md ADR-8: the maintained/
 * reference exchange-rate register. Append-only (see migration
 * docblock) — no update/delete is exposed via the API.
 */
class ExchangeRate extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<ExchangeRateFactory> */
    use HasFactory;

    public $timestamps = false;

    protected static function newFactory()
    {
        return ExchangeRateFactory::new();
    }

    protected $fillable = [
        'company_id',
        'source_currency',
        'target_currency',
        'rate',
        'effective_date',
        'source_reference',
        'created_by_user_id',
        'created_at',
    ];

    protected $casts = [
        'rate' => 'decimal:6',
        'effective_date' => 'date',
        'created_at' => 'datetime',
    ];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('exchange_rates.company_id', $companyId);
    }
}
