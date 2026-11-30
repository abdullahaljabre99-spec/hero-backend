<?php

namespace App\Domain\Workflow\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Identity\Models\User;
use App\Domain\Workflow\Enums\WorkflowState;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class WorkflowInstance extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'workflow_definition_id',
        'workflow_condition_set_id',
        'subject_type',
        'subject_id',
        'operation_type',
        'status',
        'current_step_order',
        'created_by',
        'started_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => WorkflowState::class,
            'current_step_order' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function definition(): BelongsTo
    {
        return $this->belongsTo(WorkflowDefinition::class, 'workflow_definition_id');
    }

    public function conditionSet(): BelongsTo
    {
        return $this->belongsTo(WorkflowConditionSet::class, 'workflow_condition_set_id');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(WorkflowInstanceStep::class)->orderBy('step_order');
    }

    public function actions(): HasMany
    {
        return $this->hasMany(WorkflowInstanceAction::class)->orderBy('created_at');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    public function currentStep(): ?WorkflowInstanceStep
    {
        if ($this->current_step_order === null) {
            return null;
        }

        return $this->steps()->where('step_order', $this->current_step_order)->first();
    }
}
