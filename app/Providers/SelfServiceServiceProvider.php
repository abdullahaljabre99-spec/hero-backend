<?php

namespace App\Providers;

use App\Application\Services\RequestStatusChangeDetector;
use App\Domain\Attendance\Models\AttendanceCorrectionRequest;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\HrService\Models\ServiceCatalogItem;
use App\Domain\HrService\Models\ServiceRequest;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Notification\Channels\InAppNotificationChannel;
use App\Domain\Notification\Models\Announcement;
use App\Domain\Notification\Services\NotificationDispatcher;
use App\Domain\Overtime\Models\OvertimeAssignment;
use App\Events\EmployeeRequestStatusChanged;
use App\Events\ServiceRequestLifecycleEvent;
use App\Listeners\NotifyEmployeeOnRequestStatusChange;
use App\Listeners\NotifyOnServiceRequestLifecycle;
use App\Policies\AnnouncementPolicy;
use App\Policies\ServiceCatalogItemPolicy;
use App\Policies\ServiceRequestPolicy;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Phase 14 wiring, kept out of AppServiceProvider so no earlier phase file
 * changes: policies, the channel-agnostic notification abstraction (ADR-9) and
 * the status-change -> notification event bridge for employee-owned requests.
 */
class SelfServiceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Channels are tagged: e-mail/push/SMS are added later by tagging another
        // NotificationChannel here — no module that raises intents changes.
        $this->app->tag([InAppNotificationChannel::class], 'notification.channels');

        $this->app->bind(
            NotificationDispatcher::class,
            fn ($app) => new NotificationDispatcher($app->tagged('notification.channels')),
        );
    }

    public function boot(): void
    {
        Gate::policy(ServiceCatalogItem::class, ServiceCatalogItemPolicy::class);
        Gate::policy(ServiceRequest::class, ServiceRequestPolicy::class);
        Gate::policy(Announcement::class, AnnouncementPolicy::class);

        Event::listen(ServiceRequestLifecycleEvent::class, NotifyOnServiceRequestLifecycle::class);
        Event::listen(EmployeeRequestStatusChanged::class, NotifyEmployeeOnRequestStatusChange::class);

        $detect = fn (string $type, array $statuses) => fn ($model) => app(RequestStatusChangeDetector::class)->handle($model, $type, $statuses);

        LeaveRequest::updated($detect('leave', ['approved', 'rejected', 'cancelled']));
        FinancialRequest::updated($detect('financial_request', [
            'under_review', 'pending_approval', 'approved', 'rejected', 'pending_disbursement',
            'disbursed', 'overdue', 'fully_paid', 'cancelled',
        ]));
        AttendanceCorrectionRequest::updated($detect('attendance_correction', ['approved', 'rejected', 'applied', 'cancelled']));
        OvertimeAssignment::updated($detect('overtime_assignment', ['approved', 'rejected', 'returned', 'cancelled']));
    }
}
