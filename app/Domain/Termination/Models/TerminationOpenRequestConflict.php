<?php

namespace App\Domain\Termination\Models;

use App\Domain\Termination\Concerns\ScopedToCompany;
use Illuminate\Database\Eloquent\Model;

class TerminationOpenRequestConflict extends Model
{
    use ScopedToCompany;

    public const STATUS_OPEN = 'open';

    public const STATUS_RESOLVED = 'resolved';

    public const RESOLUTION_ACKNOWLEDGED = 'acknowledged';

    public const RESOLUTION_RESOLVED_EXTERNALLY = 'resolved_externally';

    protected $table = 'termination_open_request_conflicts';

    protected $fillable = [
        'company_id', 'termination_case_id', 'request_type', 'request_id', 'status_at_detection', 'detected_at',
        'status', 'resolution', 'resolution_notes', 'resolved_by_user_id', 'resolved_at',
    ];

    protected $casts = ['detected_at' => 'datetime', 'resolved_at' => 'datetime'];
}
