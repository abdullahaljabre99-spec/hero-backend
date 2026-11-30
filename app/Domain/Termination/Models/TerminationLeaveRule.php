<?php

namespace App\Domain\Termination\Models;

use App\Domain\Termination\Concerns\ScopedToCompany;
use Illuminate\Database\Eloquent\Model;

/** A row marks a company leave type as payable (accrued balance settled) on termination. */
class TerminationLeaveRule extends Model
{
    use ScopedToCompany;

    protected $fillable = ['company_id', 'leave_type_id'];
}
