<?php

namespace App\Application\Actions\HrService;

use App\Application\Services\Attachment\RequestAttachmentService;
use App\Domain\HrService\Enums\AttachmentPolicy;
use App\Domain\HrService\Enums\ServiceRequestStatus;
use App\Domain\HrService\Exceptions\HrServiceException;
use App\Domain\HrService\Models\ServiceRequest;
use App\Domain\HrService\Models\ServiceRequestEvent;
use App\Domain\HrService\Services\ServiceRequestDataValidator;
use App\Events\ServiceRequestLifecycleEvent;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The single place a service request changes status (ADR-44). Every transition
 * re-reads the row under lock, checks the closed state machine, appends an
 * immutable history event and raises the lifecycle event after commit.
 * Authorization (who may call which transition) is the caller's policy check.
 */
class TransitionServiceRequestAction
{
    public function __construct(private readonly ServiceRequestDataValidator $validator) {}

    /** @throws HrServiceException|ValidationException */
    public function submit(ServiceRequest $request, int $actorUserId): ServiceRequest
    {
        return $this->transition($request, ServiceRequestStatus::Submitted, 'submitted', $actorUserId, null, function (ServiceRequest $locked) {
            $this->validator->validate($locked->fields_snapshot ?? [], $locked->submitted_data ?? [], enforceRequired: true);

            if ($locked->attachment_policy === AttachmentPolicy::Required && ! app(RequestAttachmentService::class)->hasVerifiedAttachment($locked)) {
                throw HrServiceException::attachmentRequired();
            }

            $locked->submitted_at ??= now();
            // The SLA clock starts at the first submission and is not restarted by a resubmission.
            if ($locked->due_at === null && $locked->sla_hours !== null) {
                $locked->due_at = $locked->submitted_at->copy()->addHours($locked->sla_hours);
            }
        });
    }

    public function startReview(ServiceRequest $request, int $reviewerUserId): ServiceRequest
    {
        return $this->transition($request, ServiceRequestStatus::UnderReview, 'review_started', $reviewerUserId, null, function (ServiceRequest $locked) use ($reviewerUserId) {
            $locked->reviewed_by_user_id = $reviewerUserId;
            $locked->review_started_at = now();
        });
    }

    public function approve(ServiceRequest $request, int $deciderUserId, ?string $reason): ServiceRequest
    {
        return $this->transition($request, ServiceRequestStatus::Approved, 'approved', $deciderUserId, $reason, function (ServiceRequest $locked) use ($deciderUserId, $reason) {
            $locked->decided_by_user_id = $deciderUserId;
            $locked->decided_at = now();
            $locked->decision_reason = $reason;
        });
    }

    public function reject(ServiceRequest $request, int $deciderUserId, string $reason): ServiceRequest
    {
        return $this->transition($request, ServiceRequestStatus::Rejected, 'rejected', $deciderUserId, $reason, function (ServiceRequest $locked) use ($deciderUserId, $reason) {
            $locked->decided_by_user_id = $deciderUserId;
            $locked->decided_at = now();
            $locked->decision_reason = $reason;
        });
    }

    public function returnForChanges(ServiceRequest $request, int $actorUserId, string $reason): ServiceRequest
    {
        return $this->transition($request, ServiceRequestStatus::Returned, 'returned', $actorUserId, $reason, function (ServiceRequest $locked) use ($actorUserId, $reason) {
            $locked->returned_by_user_id = $actorUserId;
            $locked->returned_at = now();
            $locked->return_reason = $reason;
        });
    }

    public function complete(ServiceRequest $request, int $actorUserId, ?string $notes): ServiceRequest
    {
        return $this->transition($request, ServiceRequestStatus::Completed, 'completed', $actorUserId, $notes, function (ServiceRequest $locked) use ($actorUserId, $notes) {
            $locked->completed_by_user_id = $actorUserId;
            $locked->completed_at = now();
            $locked->completion_notes = $notes;
        });
    }

    /** Requester withdrawal; allowed only until a decision exists. */
    public function cancel(ServiceRequest $request, int $actorUserId, ?string $reason): ServiceRequest
    {
        return $this->transition($request, ServiceRequestStatus::Cancelled, 'cancelled', $actorUserId, $reason, function (ServiceRequest $locked) use ($actorUserId, $reason) {
            if (! $locked->status->isCancellableByRequester()) {
                throw HrServiceException::invalidTransition($locked->status->value, ServiceRequestStatus::Cancelled->value);
            }
            $locked->cancelled_by_user_id = $actorUserId;
            $locked->cancelled_at = now();
            $locked->cancellation_reason = $reason;
        });
    }

    private function transition(ServiceRequest $request, ServiceRequestStatus $target, string $eventType, int $actorUserId, ?string $notes, Closure $mutate): ServiceRequest
    {
        return DB::transaction(function () use ($request, $target, $eventType, $actorUserId, $notes, $mutate) {
            $locked = ServiceRequest::withoutGlobalScopes()
                ->where('company_id', $request->company_id)
                ->lockForUpdate()
                ->findOrFail($request->id);

            $from = $locked->status;

            if (! $from->canTransitionTo($target)) {
                throw HrServiceException::invalidTransition($from->value, $target->value);
            }

            $mutate($locked);
            $locked->status = $target;
            $locked->save();

            $event = ServiceRequestEvent::create([
                'company_id' => $locked->company_id,
                'service_request_id' => $locked->id,
                'event_type' => $eventType,
                'from_status' => $from->value,
                'to_status' => $target->value,
                'actor_user_id' => $actorUserId,
                'notes' => $notes,
            ]);

            ServiceRequestLifecycleEvent::dispatch($eventType, (int) $locked->company_id, (int) $locked->id, (int) $event->id, $actorUserId);

            return $locked->fresh();
        });
    }
}
