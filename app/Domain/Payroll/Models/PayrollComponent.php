<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Payroll\Enums\PayrollAmountType;
use App\Domain\Payroll\Enums\PayrollComponentType;
use Database\Factories\PayrollComponentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * docs/DATABASE.md §24 "payroll_components". Deactivate via `status`
 * (matches leave_types); soft delete retained for the rare case of a
 * genuine data-entry removal, per docs/ARCHITECTURE.md §15A precedent.
 */
class PayrollComponent extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<PayrollComponentFactory> */
    use HasFactory;

    use SoftDeletes;

    protected static function newFactory()
    {
        return PayrollComponentFactory::new();
    }

    protected $fillable = [
        'company_id',
        'name',
        'code',
        'type',
        'amount_type',
        'category',
        'fixed_amount',
        'percentage_value',
        'calculation_method',
        'currency',
        'start_date',
        'end_date',
        'show_on_payslip',
        'affects_gross',
        'affects_net',
        'status',
        'employee_ids',
    ];

    protected $casts = [
        'type' => PayrollComponentType::class,
        'amount_type' => PayrollAmountType::class,
        'fixed_amount' => 'decimal:2',
        'percentage_value' => 'decimal:4',
        'start_date' => 'date',
        'end_date' => 'date',
        'show_on_payslip' => 'boolean',
        'affects_gross' => 'boolean',
        'affects_net' => 'boolean',
        'employee_ids' => 'array',
    ];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('payroll_components.company_id', $companyId);
    }

    public function scopeActive(Builder $builder): Builder
    {
        return $builder->where('status', 'active');
    }

    /** True if this component applies on the given date (validity window). */
    public function isEffectiveOn(string $date): bool
    {
        if ($this->start_date !== null && $this->start_date->toDateString() > $date) {
            return false;
        }

        if ($this->end_date !== null && $this->end_date->toDateString() < $date) {
            return false;
        }

        return true;
    }

    public function isEffectiveForPeriod(string $periodStart, string $periodEnd): bool
    {
        if ($this->start_date !== null && $this->start_date->toDateString() > $periodEnd) {
            return false;
        }

        if ($this->end_date !== null && $this->end_date->toDateString() < $periodStart) {
            return false;
        }

        return true;
    }
}
