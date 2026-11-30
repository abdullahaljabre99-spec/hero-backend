<?php

namespace App\Domain\Leave\Models;

use App\Domain\Leave\Enums\LeaveBalanceEntryType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * docs/DATABASE.md §21 leave_balance_entries. Append-only ledger row; never
 * updated/deleted through normal application flow (LeaveBalanceService only
 * ever inserts). A mistaken entry is reversed by posting an opposite entry.
 *
 * @property int $id
 * @property int $company_id
 * @property int $leave_balance_account_id
 * @property string $entry_type
 * @property float $amount_days
 * @property string|null $source_type
 * @property int|null $source_id
 */
class LeaveBalanceEntry extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $fillable = [
        'company_id',
        'leave_balance_account_id',
        'entry_type',
        'amount_days',
        'source_type',
        'source_id',
        'reason',
        'actor_user_id',
        'created_at',
    ];

    protected $casts = [
        'entry_type' => LeaveBalanceEntryType::class,
        'amount_days' => 'decimal:2',
        'created_at' => 'datetime',
    ];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('leave_balance_entries.company_id', $companyId);
    }

    public function account()
    {
        return $this->belongsTo(LeaveBalanceAccount::class, 'leave_balance_account_id');
    }

    public function source()
    {
        return $this->morphTo();
    }
}
