<?php

namespace App\Domain\Performance\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Employee\Models\Employee;
use App\Domain\Performance\Enums\PerformanceEvaluationStatus;
use App\Domain\Workflow\Models\WorkflowDefinition;
use App\Domain\Workflow\Models\WorkflowInstance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PerformanceEvaluation extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'template_id', 'workflow_definition_id', 'workflow_instance_id', 'employee_id', 'period_label', 'status',
        'self_assessment_enabled', 'opened_by_user_id', 'closed_at',
    ];

    protected $casts = [
        'status' => PerformanceEvaluationStatus::class,
        'self_assessment_enabled' => 'boolean',
        'closed_at' => 'datetime',
    ];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('performance_evaluations.company_id', $companyId);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(PerformanceTemplate::class, 'template_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function workflowDefinition(): BelongsTo
    {
        return $this->belongsTo(WorkflowDefinition::class);
    }

    public function workflowInstance(): BelongsTo
    {
        return $this->belongsTo(WorkflowInstance::class);
    }

    public function scores(): HasMany
    {
        return $this->hasMany(PerformanceScore::class, 'evaluation_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(PerformanceEvaluationEvent::class, 'evaluation_id')->orderBy('id');
    }
}
