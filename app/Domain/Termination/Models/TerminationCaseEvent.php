<?php

namespace App\Domain\Termination\Models;

use App\Domain\Termination\Concerns\ScopedToCompany;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Append-only termination history: it can be created, never updated or deleted. */
class TerminationCaseEvent extends Model
{
    use ScopedToCompany;

    public const UPDATED_AT = null;

    protected $fillable = [
        'company_id', 'termination_case_id', 'event_type', 'from_status', 'to_status', 'actor_user_id', 'reason',
        'subject_type', 'subject_id', 'previous_manager_employee_id', 'new_manager_employee_id',
    ];

    protected $casts = ['created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Termination history is append-only.'));
        static::deleting(fn () => throw new LogicException('Termination history is append-only.'));
    }
}
