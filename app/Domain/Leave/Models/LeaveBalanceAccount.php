<?php

namespace App\Domain\Leave\Models;

use App\Domain\Employee\Models\Employee;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/DATABASE.md §21. Ledger header (one per employee/leave_type/period_year).
 * Running totals are cached here and recomputed by LeaveBalanceService from
 * leave_balance_entries every time an entry is posted — never hand-edited.
 *
 * See LeaveType.php docblock re: tenant-scoping approach (explicit guards,
 * not a guessed BelongsToCompany import).
 *
 * @property int $id
 * @property int $company_id
 * @property int $employee_id
 * @property int $leave_type_id
 * @property int $period_year
 * @property float $opening_days
 * @property float $entitlement_days
 * @property float $earned_days
 * @property float $carried_days
 * @property float $used_days
 * @property float $reserved_days
 * @property float $adjustment_days
 * @property float $available_days
 */
class LeaveBalanceAccount extends Model
{
    use HasFactory;

    protected $fillable = [
        'company_id',
        'employee_id',
        'leave_type_id',
        'period_year',
        'opening_days',
        'entitlement_days',
        'earned_days',
        'carried_days',
        'used_days',
        'reserved_days',
        'adjustment_days',
        'available_days',
    ];

    protected $casts = [
        'opening_days' => 'decimal:2',
        'entitlement_days' => 'decimal:2',
        'earned_days' => 'decimal:2',
        'carried_days' => 'decimal:2',
        'used_days' => 'decimal:2',
        'reserved_days' => 'decimal:2',
        'adjustment_days' => 'decimal:2',
        'available_days' => 'decimal:2',
    ];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('leave_balance_accounts.company_id', $companyId);
    }

    public function leaveType()
    {
        return $this->belongsTo(LeaveType::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function entries()
    {
        return $this->hasMany(LeaveBalanceEntry::class);
    }

    /**
     * docs/MODULES.md §15: available = entitlement + carried + adjustments - used - reserved.
     * opening/earned are informational running totals (part of "entitlement" once
     * granted) and are intentionally not separate terms in this formula, matching
     * the documented formula exactly.
     */
    public function recomputeAvailable(): float
    {
        return round(
            (float) $this->entitlement_days
            + (float) $this->carried_days
            + (float) $this->adjustment_days
            - (float) $this->used_days
            - (float) $this->reserved_days,
            2
        );
    }
}
