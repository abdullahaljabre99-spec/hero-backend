<?php

namespace App\Domain\Company\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use Database\Factories\CompanySettingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Holds ONLY genuinely global, non-domain-specific settings — timezone,
 * locale, date/time format, default currency, fiscal year start.
 *
 * Do NOT add domain policy fields here (leave rules, payroll components,
 * workflow definitions, etc.) — those belong in their own domain's
 * configuration tables. See docs/ARCHITECTURE.md §6A and ADR-7/ADR-12.
 */
class CompanySetting extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<CompanySettingFactory> */
    use HasFactory;

    protected static function newFactory()
    {
        return CompanySettingFactory::new();
    }

    protected $fillable = [
        'company_id',
        'timezone',
        'locale',
        'date_format',
        'time_format',
        'default_currency',
        'fiscal_year_start_month',
        'fiscal_year_start_day',
    ];

    protected function casts(): array
    {
        return [
            'fiscal_year_start_month' => 'integer',
            'fiscal_year_start_day' => 'integer',
        ];
    }
}
