<?php

namespace App\Domain\Workflow\Models;

use App\Domain\Identity\Models\User;
use App\Domain\Workflow\Enums\WorkflowActionType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only by convention: no controller/service in this codebase ever
 * calls update()/save() on an existing row of this model after creation.
 */
class WorkflowInstanceAction extends Model
{
    protected $fillable = [
        'workflow_instance_id',
        'workflow_instance_step_id',
        'action',
        'actor_user_id',
        'reason',
        'from_status',
        'to_status',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'action' => WorkflowActionType::class,
            'metadata' => 'array',
        ];
    }

    public function instance(): BelongsTo
    {
        return $this->belongsTo(WorkflowInstance::class, 'workflow_instance_id');
    }

    public function step(): BelongsTo
    {
        return $this->belongsTo(WorkflowInstanceStep::class, 'workflow_instance_step_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
