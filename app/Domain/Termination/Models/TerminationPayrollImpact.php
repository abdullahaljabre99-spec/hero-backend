<?php

namespace App\Domain\Termination\Models;

use App\Domain\Termination\Concerns\ScopedToCompany;
use Illuminate\Database\Eloquent\Model;

class TerminationPayrollImpact extends Model
{
    use ScopedToCompany;

    protected $fillable = [
        'company_id', 'termination_case_id', 'employee_id', 'payroll_period_id', 'payroll_employee_record_id',
        'affected_from', 'affected_to', 'affected_days', 'period_days', 'amount', 'currency', 'direction',
        'explanation', 'created_by_user_id',
    ];

    protected $casts = ['affected_from' => 'date', 'affected_to' => 'date', 'amount' => 'decimal:2'];
}
