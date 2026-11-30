<?php

namespace App\Application\Actions\Notification;

use App\Domain\Notification\Models\Announcement;
use App\Domain\Notification\Models\AnnouncementAudience;
use App\Domain\Notification\Services\AnnouncementAudienceResolver;
use App\Domain\Notification\Services\NotificationDispatcher;
use App\Domain\Notification\Services\PermissionAudienceResolver;
use App\Domain\Notification\Support\NotificationIntent;
use Illuminate\Support\Facades\DB;

/**
 * Publishes an announcement to all employees or to selected groups of ONE
 * company, keeping the message and its audience as an immutable audit record
 * separate from workflow notifications (docs/DATABASE.md §38).
 */
class PublishAnnouncementAction
{
    public function __construct(
        private readonly AnnouncementAudienceResolver $employees,
        private readonly PermissionAudienceResolver $users,
        private readonly NotificationDispatcher $dispatcher,
    ) {}

    /**
     * @param  array{branch_ids?: list<int>, department_ids?: list<int>, section_ids?: list<int>, employee_ids?: list<int>}  $targets
     */
    public function execute(int $companyId, string $title, string $body, bool $everyone, array $targets, int $actorUserId): Announcement
    {
        return DB::transaction(function () use ($companyId, $title, $body, $everyone, $targets, $actorUserId) {
            $userIds = $this->users->userIdsForEmployees($companyId, $this->employees->employeeIds($companyId, $everyone, $targets));

            $announcement = Announcement::create([
                'company_id' => $companyId,
                'title' => $title,
                'body' => $body,
                'audience_type' => $everyone ? Announcement::AUDIENCE_ALL : Announcement::AUDIENCE_SELECTED,
                'recipient_count' => count($userIds),
                'created_by_user_id' => $actorUserId,
                'published_at' => now(),
            ]);

            if (! $everyone) {
                foreach (['branch_ids' => 'branch_id', 'department_ids' => 'department_id', 'section_ids' => 'section_id', 'employee_ids' => 'employee_id'] as $key => $column) {
                    foreach (array_unique($targets[$key] ?? []) as $id) {
                        AnnouncementAudience::create(['company_id' => $companyId, 'announcement_id' => $announcement->id, $column => $id]);
                    }
                }
            }

            $this->dispatcher->dispatch(new NotificationIntent(
                companyId: $companyId,
                eventType: 'announcement.published',
                title: $title,
                body: $body,
                sourceType: 'announcement',
                sourceId: (int) $announcement->id,
                dedupeKey: 'announcement:'.$announcement->id,
            ), $userIds);

            return $announcement->fresh();
        });
    }
}
