<?php

namespace App\Domain\Leave\Models;

use App\Domain\Employee\Models\Employee;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * docs/DATABASE.md §20. Company-defined leave type. Soft-deletable per ADR-6:
 * a deactivated type must remain resolvable by historical leave_requests and
 * leave_balance_accounts rows that reference it.
 *
 * NOTE on tenant scoping: the project's existing `BelongsToCompany` trait +
 * `CompanyScope` global scope were never supplied as source in this chat's
 * evidence (only referenced by name in the Phase 5/6 reports), and guessing
 * their namespace risks a fatal "class not found" if wrong. Following the
 * exact fallback discipline Phase 5 already used for `BelongsToCompanyRule`
 * (implementation report §"Cross-company validation"), this model skips the
 * unconfirmed trait and relies on the *primary, actually-proven* mechanism
 * from Phase 5/6: explicit `company_id` guards in every controller/service/
 * action (never a client-supplied value trusted alone), plus a `forCompany`
 * query scope here for convenience. If `App\Domain\Company\Concerns\BelongsToCompany`
 * is confirmed to exist, add `use BelongsToCompany;` to this model — additive,
 * not a behavior change.
 *
 * @property int $id
 * @property int $company_id
 * @property string $name
 * @property string $code
 * @property bool $is_paid
 * @property bool $deducts_balance
 * @property float $annual_entitlement_days
 * @property array|null $tenure_entitlement_rules
 * @property string $accrual_method
 * @property string $carryover_rule
 * @property float|null $carryover_max_days
 * @property float $minimum_request_days
 * @property float|null $maximum_request_days
 * @property bool $half_day_allowed
 * @property bool $attachment_required
 * @property bool $allowed_during_probation
 * @property array|null $eligible_employee_categories
 * @property string $workflow_operation_code
 * @property bool $affects_payroll
 * @property bool $affects_attendance
 * @property string $renewal_behavior
 * @property string $status
 */
class LeaveType extends Model
{
    use HasFactory;
    use SoftDeletes;

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('leave_types.company_id', $companyId);
    }

    protected $fillable = [
        'company_id',
        'name',
        'code',
        'description',
        'is_paid',
        'deducts_balance',
        'annual_entitlement_days',
        'tenure_entitlement_rules',
        'accrual_method',
        'carryover_rule',
        'carryover_max_days',
        'minimum_request_days',
        'maximum_request_days',
        'half_day_allowed',
        'hourly_allowed',
        'hours_per_day',
        'attachment_required',
        'allowed_during_probation',
        'eligible_employee_categories',
        'workflow_operation_code',
        'affects_payroll',
        'affects_attendance',
        'renewal_behavior',
        'status',
    ];

    protected $casts = [
        'is_paid' => 'boolean',
        'deducts_balance' => 'boolean',
        'annual_entitlement_days' => 'decimal:2',
        'tenure_entitlement_rules' => 'array',
        'carryover_max_days' => 'decimal:2',
        'minimum_request_days' => 'decimal:2',
        'maximum_request_days' => 'decimal:2',
        'half_day_allowed' => 'boolean',
        'hourly_allowed' => 'boolean',
        'hours_per_day' => 'decimal:2',
        'attachment_required' => 'boolean',
        'allowed_during_probation' => 'boolean',
        'eligible_employee_categories' => 'array',
        'affects_payroll' => 'boolean',
        'affects_attendance' => 'boolean',
    ];

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function annualEntitlementFor(Employee $employee, int $periodYear): float
    {
        $serviceDate = $employee->work_start_date ?? $employee->hire_date;
        $serviceDate = $serviceDate ? Carbon::parse($serviceDate) : null;
        $assessmentDate = $this->renewal_behavior === 'anniversary' && $serviceDate
            ? Carbon::create($periodYear, $serviceDate->month, min($serviceDate->day, Carbon::create($periodYear, $serviceDate->month, 1)->daysInMonth))
            : Carbon::create($periodYear, 1, 1);
        $yearsOfService = $serviceDate
            ? max(0, $serviceDate->diffInYears($assessmentDate))
            : 0;
        $applicableRule = collect($this->tenure_entitlement_rules ?? [])
            ->filter(fn (array $rule) => (int) ($rule['minimum_years'] ?? PHP_INT_MAX) <= $yearsOfService)
            ->sortByDesc('minimum_years')
            ->first();

        return (float) ($applicableRule['annual_entitlement_days'] ?? $this->annual_entitlement_days);
    }

    public function leaveRequests()
    {
        return $this->hasMany(LeaveRequest::class);
    }

    public function balanceAccounts()
    {
        return $this->hasMany(LeaveBalanceAccount::class);
    }
}
