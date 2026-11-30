<?php

namespace App\Listeners;

use App\Domain\HrService\Models\ServiceRequest;
use App\Domain\Notification\Services\NotificationDispatcher;
use App\Domain\Notification\Services\PermissionAudienceResolver;
use App\Domain\Notification\Support\NotificationIntent;
use App\Events\ServiceRequestLifecycleEvent;
use Throwable;

/**
 * Service request -> notifications (docs/WORKFLOWS.md §24).
 *  - submitted: holders of `hr_services.requests.review` in the company (never the requester);
 *  - every handler decision: the requesting employee.
 * A notification failure must never break the already-committed business
 * operation, so failures are reported, not thrown.
 */
class NotifyOnServiceRequestLifecycle
{
    private const EMPLOYEE_MESSAGES = [
        'review_started' => 'Your service request is now under review',
        'approved' => 'Your service request was approved',
        'rejected' => 'Your service request was rejected',
        'returned' => 'Your service request was returned for changes',
        'completed' => 'Your service request was completed',
    ];

    public function handle(ServiceRequestLifecycleEvent $event): void
    {
        try {
            // Resolved inside the guard: a failing channel must never break the committed operation.
            $dispatcher = app(NotificationDispatcher::class);
            $audience = app(PermissionAudienceResolver::class);

            $request = ServiceRequest::withoutGlobalScopes()
                ->where('company_id', $event->companyId)
                ->find($event->serviceRequestId);

            if ($request === null) {
                return;
            }

            $dedupe = 'service_request_event:'.($event->serviceRequestEventId ?? $event->type.':'.$request->id);

            if ($event->type === 'submitted') {
                $reviewers = array_diff(
                    $audience->userIdsWithPermission($event->companyId, 'hr_services.requests.review'),
                    $audience->userIdsForEmployees($event->companyId, [(int) $request->employee_id]),
                );

                $dispatcher->dispatch(new NotificationIntent(
                    companyId: $event->companyId,
                    eventType: 'service_request.submitted',
                    title: 'A new HR service request needs review',
                    body: $request->service_name,
                    sourceType: 'service_request',
                    sourceId: (int) $request->id,
                    dedupeKey: $dedupe,
                ), array_values($reviewers));

                return;
            }

            $title = self::EMPLOYEE_MESSAGES[$event->type] ?? null;
            if ($title === null) {
                return; // e.g. the requester's own cancellation
            }

            $dispatcher->dispatch(new NotificationIntent(
                companyId: $event->companyId,
                eventType: 'service_request.'.$event->type,
                title: $title,
                body: $request->service_name,
                sourceType: 'service_request',
                sourceId: (int) $request->id,
                dedupeKey: $dedupe,
            ), $audience->userIdsForEmployees($event->companyId, [(int) $request->employee_id]));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
