<?php

namespace App\Domain\Overtime\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use Database\Factories\OvertimeRuleFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * docs/DATABASE.md §23 calculation inputs "company rules", "minimum
 * overtime", "maximum overtime". One row per company (see migration).
 *
 * @property int $id
 * @property int $company_id
 * @property int $minimum_overtime_minutes
 * @property int|null $maximum_overtime_minutes_per_assignment
 * @property int|null $maximum_overtime_minutes_per_day
 * @property int|null $maximum_overtime_minutes_per_month
 * @property int $rounding_increment_minutes
 * @property string $rounding_method
 * @property float $normal_calculation_rate
 * @property float $holiday_calculation_rate
 * @property float $night_calculation_rate
 */
class OvertimeRule extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<OvertimeRuleFactory> */
    use HasFactory;

    protected static function newFactory()
    {
        return OvertimeRuleFactory::new();
    }

    protected $fillable = [
        'company_id',
        'minimum_overtime_minutes',
        'maximum_overtime_minutes_per_assignment',
        'maximum_overtime_minutes_per_day',
        'maximum_overtime_minutes_per_month',
        'rounding_increment_minutes',
        'rounding_method',
        'normal_calculation_rate',
        'holiday_calculation_rate',
        'night_calculation_rate',
    ];

    protected function casts(): array
    {
        return [
            'minimum_overtime_minutes' => 'integer',
            'maximum_overtime_minutes_per_assignment' => 'integer',
            'maximum_overtime_minutes_per_day' => 'integer',
            'maximum_overtime_minutes_per_month' => 'integer',
            'rounding_increment_minutes' => 'integer',
            'normal_calculation_rate' => 'decimal:2',
            'holiday_calculation_rate' => 'decimal:2',
            'night_calculation_rate' => 'decimal:2',
        ];
    }

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('overtime_rules.company_id', $companyId);
    }

    /**
     * Rounds $minutes according to this rule's configured rounding
     * method/increment. Never applied to the stored raw actual_minutes
     * evidence — only used when producing a suggested approved_minutes
     * value (see OvertimeCalculationService).
     */
    public function round(int $minutes): int
    {
        $increment = max(1, $this->rounding_increment_minutes);

        return match ($this->rounding_method) {
            'up' => (int) (ceil($minutes / $increment) * $increment),
            'down' => (int) (floor($minutes / $increment) * $increment),
            default => (int) (round($minutes / $increment) * $increment),
        };
    }
}
