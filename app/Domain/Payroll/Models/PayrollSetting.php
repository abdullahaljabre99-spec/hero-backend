<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use Database\Factories\PayrollSettingFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * docs/WORKFLOWS.md §21 "Warnings ... depends on company configuration."
 * One row per company (singleton), mirroring OvertimeRule exactly.
 */
class PayrollSetting extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<PayrollSettingFactory> */
    use HasFactory;

    protected static function newFactory()
    {
        return PayrollSettingFactory::new();
    }

    protected $fillable = [
        'company_id',
        'standard_month_days',
        'standard_hours_per_day',
        'overtime_rate_multiplier',
        'late_deduction_method',
        'late_deduction_rate_multiplier',
        'absence_deduction_method',
        'absence_deduction_rate_multiplier',
        'abnormal_salary_variance_percent',
        'block_on_missing_salary',
        'block_on_missing_attendance',
        'block_on_abnormal_salary',
        'block_on_unapproved_overtime',
        'block_on_loan_without_repayment_plan',
        'calculation_profiles',
        'employee_profile_assignments',
    ];

    protected function casts(): array
    {
        return [
            'standard_month_days' => 'integer',
            'standard_hours_per_day' => 'decimal:2',
            'overtime_rate_multiplier' => 'decimal:2',
            'late_deduction_rate_multiplier' => 'decimal:2',
            'absence_deduction_rate_multiplier' => 'decimal:2',
            'abnormal_salary_variance_percent' => 'integer',
            'block_on_missing_salary' => 'boolean',
            'block_on_missing_attendance' => 'boolean',
            'block_on_abnormal_salary' => 'boolean',
            'block_on_unapproved_overtime' => 'boolean',
            'block_on_loan_without_repayment_plan' => 'boolean',
            'calculation_profiles' => 'array',
            'employee_profile_assignments' => 'array',
        ];
    }

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('payroll_settings.company_id', $companyId);
    }
}
