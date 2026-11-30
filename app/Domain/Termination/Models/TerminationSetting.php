<?php

namespace App\Domain\Termination\Models;

use App\Domain\Termination\Concerns\ScopedToCompany;
use Illuminate\Database\Eloquent\Model;

/** One row per company. Every flag is opt-in (default not enforced). */
class TerminationSetting extends Model
{
    use ScopedToCompany;

    protected $fillable = ['company_id', 'block_on_outstanding_liabilities', 'required_entitlements'];

    protected $casts = ['block_on_outstanding_liabilities' => 'boolean', 'required_entitlements' => 'array'];
}
