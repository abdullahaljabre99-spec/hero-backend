<?php

namespace App\Domain\Termination\Models;

use App\Domain\Termination\Concerns\ScopedToCompany;
use App\Domain\Termination\Enums\FinalSettlementStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FinalSettlement extends Model
{
    use ScopedToCompany;

    protected $fillable = [
        'company_id', 'termination_case_id', 'employee_id', 'status', 'currency', 'calculation_version',
        'salary_from_date', 'salary_to_date', 'window_days', 'standard_month_days', 'daily_rate',
        'total_dues', 'total_deductions', 'net_amount', 'payable_amount', 'shortfall_amount',
        'workflow_instance_id', 'payment_reference',
        'calculated_by_user_id', 'calculated_at', 'hr_reviewed_by_user_id', 'hr_reviewed_at',
        'finance_reviewed_by_user_id', 'finance_reviewed_at', 'approved_by_user_id', 'approved_at',
        'paid_by_user_id', 'paid_at', 'closed_by_user_id', 'closed_at', 'decision_reason',
    ];

    protected function casts(): array
    {
        return [
            'status' => FinalSettlementStatus::class,
            'salary_from_date' => 'date',
            'salary_to_date' => 'date',
            'daily_rate' => 'decimal:6',
            'total_dues' => 'decimal:2',
            'total_deductions' => 'decimal:2',
            'net_amount' => 'decimal:2',
            'payable_amount' => 'decimal:2',
            'shortfall_amount' => 'decimal:2',
            'calculated_at' => 'datetime',
            'hr_reviewed_at' => 'datetime',
            'finance_reviewed_at' => 'datetime',
            'approved_at' => 'datetime',
            'paid_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function terminationCase(): BelongsTo
    {
        return $this->belongsTo(TerminationCase::class)->withoutGlobalScopes();
    }

    /** All versions (history). */
    public function lines(): HasMany
    {
        return $this->hasMany(FinalSettlementLine::class)->withoutGlobalScopes()->orderBy('calculation_version')->orderBy('id');
    }

    public function currentLines(): HasMany
    {
        return $this->hasMany(FinalSettlementLine::class)->withoutGlobalScopes()
            ->where('calculation_version', $this->calculation_version)->orderBy('id');
    }
}
