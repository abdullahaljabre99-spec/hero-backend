<?php

namespace App\Domain\Workflow\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkflowDefinitionStep extends Model
{
    protected $fillable = [
        'workflow_condition_set_id',
        'step_order',
        'name',
        'approver_strategy_type',
        'approver_strategy_config',
        'is_final_approval',
    ];

    protected function casts(): array
    {
        return [
            'approver_strategy_config' => 'array',
            'is_final_approval' => 'boolean',
            'step_order' => 'integer',
        ];
    }

    public function conditionSet(): BelongsTo
    {
        return $this->belongsTo(WorkflowConditionSet::class, 'workflow_condition_set_id');
    }
}
