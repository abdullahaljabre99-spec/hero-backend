<?php

namespace App\Domain\Termination\Models;

use App\Domain\Termination\Concerns\ScopedToCompany;
use Illuminate\Database\Eloquent\Model;

class SettlementEntitlementDecision extends Model
{
    use ScopedToCompany;

    public const OUTCOME_INCLUDED = 'included';

    public const OUTCOME_NOT_APPLICABLE = 'not_applicable';

    protected $fillable = ['company_id', 'final_settlement_id', 'code', 'outcome', 'reason', 'decided_by_user_id', 'decided_at'];

    protected $casts = ['decided_at' => 'datetime'];
}
