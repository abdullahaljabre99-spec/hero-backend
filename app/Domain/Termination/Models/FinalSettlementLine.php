<?php

namespace App\Domain\Termination\Models;

use App\Domain\Termination\Concerns\ScopedToCompany;
use Illuminate\Database\Eloquent\Model;

class FinalSettlementLine extends Model
{
    use ScopedToCompany;

    protected $fillable = [
        'company_id', 'final_settlement_id', 'calculation_version', 'direction', 'category', 'description', 'quantity',
        'amount', 'currency', 'source_amount', 'source_currency', 'exchange_rate', 'exchange_rate_source',
        'source_type', 'source_id', 'basis', 'is_manual', 'created_by_user_id', 'entitlement_code',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'source_amount' => 'decimal:2',
        'is_manual' => 'boolean',
    ];
}
