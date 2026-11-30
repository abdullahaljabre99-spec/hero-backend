<?php

namespace App\Domain\Termination\Models;

use App\Domain\Termination\Concerns\ScopedToCompany;
use Illuminate\Database\Eloquent\Model;

/** Company-defined termination reason vocabulary (resignation, contract expiry, ...). */
class TerminationReason extends Model
{
    use ScopedToCompany;

    /** Employment statuses a reason may apply on close (all are excluded from payroll/leave/overtime). */
    public const FINAL_STATUSES = ['terminated', 'resigned', 'inactive'];

    protected $fillable = ['company_id', 'code', 'name', 'final_employee_status', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];
}
