<?php

namespace App\Domain\Workflow\Models;

use App\Domain\Identity\Models\User;
use App\Domain\Workflow\Enums\ApproverResolutionStatus;
use App\Domain\Workflow\Enums\StepStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkflowInstanceStep extends Model
{
    protected $fillable = [
        'workflow_instance_id',
        'step_order',
        'name',
        'approver_strategy_type',
        'approver_strategy_config',
        'is_final_approval',
        'status',
        'resolution_status',
        'resolved_approver_user_id',
        'resolution_error',
        'acted_by',
        'acted_at',
    ];

    protected function casts(): array
    {
        return [
            'approver_strategy_config' => 'array',
            'is_final_approval' => 'boolean',
            'step_order' => 'integer',
            'status' => StepStatus::class,
            'resolution_status' => ApproverResolutionStatus::class,
            'acted_at' => 'datetime',
        ];
    }

    public function instance(): BelongsTo
    {
        return $this->belongsTo(WorkflowInstance::class, 'workflow_instance_id');
    }

    public function resolvedApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_approver_user_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acted_by');
    }
}
