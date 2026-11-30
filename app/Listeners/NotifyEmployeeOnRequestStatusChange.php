<?php

namespace App\Listeners;

use App\Domain\Notification\Services\NotificationDispatcher;
use App\Domain\Notification\Services\PermissionAudienceResolver;
use App\Domain\Notification\Support\NotificationIntent;
use App\Events\EmployeeRequestStatusChanged;
use Throwable;

/**
 * Employee request decisions -> notification to the owning employee
 * (docs/WORKFLOWS.md §24: "Final Approval -> Employee Notification").
 * The approver audience of "request created" depends on an ApproverResolver
 * that does not exist yet (ADR-19/35), so no approver notification is invented.
 */
class NotifyEmployeeOnRequestStatusChange
{
    private const LABELS = [
        'leave' => 'leave request',
        'financial_request' => 'financial request',
        'attendance_correction' => 'attendance correction',
        'overtime_assignment' => 'overtime assignment',
    ];

    public function handle(EmployeeRequestStatusChanged $event): void
    {
        try {
            // Resolved inside the guard: a failing channel must never break the committed operation.
            $dispatcher = app(NotificationDispatcher::class);
            $audience = app(PermissionAudienceResolver::class);

            $label = self::LABELS[$event->requestType] ?? $event->requestType;
            $status = str_replace('_', ' ', $event->toStatus);

            $dispatcher->dispatch(new NotificationIntent(
                companyId: $event->companyId,
                eventType: $event->requestType.'.'.$event->toStatus,
                title: "Your {$label} is now {$status}",
                body: null,
                sourceType: $event->requestType,
                sourceId: $event->requestId,
                dedupeKey: "request_status:{$event->requestType}:{$event->requestId}:{$event->eventUuid}",
            ), $audience->userIdsForEmployees($event->companyId, [$event->employeeId]));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
