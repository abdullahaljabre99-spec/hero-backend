<?php

namespace App\Domain\HrService\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Employee\Models\Employee;
use App\Domain\HrService\Enums\AttachmentPolicy;
use App\Domain\HrService\Enums\ServiceRequestStatus;
use App\Domain\Workflow\Models\WorkflowInstance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ServiceRequest extends Model
{
    use BelongsToCompany;

    /**
     * Ownership and state fields are never filled from request input; actions
     * set them explicitly (company, employee, status, decision data).
     */
    protected $fillable = [
        'company_id', 'employee_id', 'service_catalog_item_id', 'status', 'submitted_data',
        'service_name', 'fields_snapshot', 'attachment_policy', 'sla_hours', 'attachment_reference',
        'created_by_user_id', 'submitted_at', 'due_at',
        'reviewed_by_user_id', 'review_started_at',
        'decided_by_user_id', 'decided_at', 'decision_reason',
        'returned_by_user_id', 'returned_at', 'return_reason',
        'completed_by_user_id', 'completed_at', 'completion_notes',
        'cancelled_by_user_id', 'cancelled_at', 'cancellation_reason',
    ];

    protected function casts(): array
    {
        return [
            'status' => ServiceRequestStatus::class,
            'attachment_policy' => AttachmentPolicy::class,
            'submitted_data' => 'array',
            'fields_snapshot' => 'array',
            'sla_hours' => 'integer',
            'submitted_at' => 'datetime',
            'due_at' => 'datetime',
            'review_started_at' => 'datetime',
            'decided_at' => 'datetime',
            'returned_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where($this->getTable().'.company_id', $companyId);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function catalogItem(): BelongsTo
    {
        return $this->belongsTo(ServiceCatalogItem::class, 'service_catalog_item_id');
    }

    public function workflowInstance(): BelongsTo
    {
        return $this->belongsTo(WorkflowInstance::class, 'workflow_instance_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(ServiceRequestEvent::class)->orderBy('id');
    }

    /** SLA is only meaningful while the request still awaits the organization. */
    public function isOverdue(): bool
    {
        return $this->due_at !== null
            && ! $this->status->isTerminal()
            && $this->due_at->isPast();
    }
}
