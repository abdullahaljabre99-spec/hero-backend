<?php

namespace App\Domain\Workflow\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WorkflowConditionSet extends Model
{
    protected $fillable = [
        'workflow_definition_id',
        'name',
        'priority',
        'conditions',
        'is_default',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'conditions' => 'array',
            'is_default' => 'boolean',
            'priority' => 'integer',
        ];
    }

    public function definition(): BelongsTo
    {
        return $this->belongsTo(WorkflowDefinition::class, 'workflow_definition_id');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(WorkflowDefinitionStep::class)->orderBy('step_order');
    }
}
