<?php

namespace App\Domain\Shift\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Employee\Models\Employee;
use Carbon\Carbon;
use Database\Factories\EmployeeScheduleAssignmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeScheduleAssignment extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<EmployeeScheduleAssignmentFactory> */
    use HasFactory;

    protected static function newFactory()
    {
        return EmployeeScheduleAssignmentFactory::new();
    }

    protected $fillable = [
        'company_id',
        'employee_id',
        'work_schedule_id',
        'shift_id',
        'effective_date',
        'end_date',
    ];

    protected function casts(): array
    {
        return [
            'effective_date' => 'date',
            'end_date' => 'date',
        ];
    }

    public function setEffectiveDateAttribute($value): void
    {
        $this->attributes['effective_date'] = $value === null
            ? null
            : Carbon::parse($value)->toDateString();
    }

    public function setEndDateAttribute($value): void
    {
        $this->attributes['end_date'] = $value === null
            ? null
            : Carbon::parse($value)->toDateString();
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function workSchedule(): BelongsTo
    {
        return $this->belongsTo(WorkSchedule::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    /**
     * The assignment active on a given date: effective_date <= $date and
     * (end_date is null or end_date >= $date). Used by the calculation
     * engine to determine which shift/schedule governed a given day —
     * never assumes the employee's CURRENT assignment applied
     * retroactively (docs/DATABASE.md §45).
     */
    public function scopeActiveOn($query, string $date)
    {
        return $query->where('effective_date', '<=', $date)
            ->where(function ($q) use ($date) {
                $q->whereNull('end_date')
                    ->orWhere('end_date', '>=', $date);
            });
    }
}
