<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use Database\Factories\PayrollWarningFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/WORKFLOWS.md §21 "Warnings" / docs/CLAUDE.md "Payroll Warnings".
 */
class PayrollWarning extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<PayrollWarningFactory> */
    use HasFactory;

    protected static function newFactory()
    {
        return PayrollWarningFactory::new();
    }

    protected $fillable = [
        'company_id',
        'payroll_employee_record_id',
        'type',
        'message',
        'blocks_approval',
        'resolved',
    ];

    protected $casts = [
        'blocks_approval' => 'boolean',
        'resolved' => 'boolean',
    ];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('payroll_warnings.company_id', $companyId);
    }

    public function employeeRecord(): BelongsTo
    {
        return $this->belongsTo(PayrollEmployeeRecord::class, 'payroll_employee_record_id');
    }
}
