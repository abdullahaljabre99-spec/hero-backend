<?php

namespace App\Domain\Notification\Channels;

use App\Domain\Notification\Contracts\NotificationChannel;
use App\Domain\Notification\Models\UserNotification;
use App\Domain\Notification\Support\NotificationIntent;
use Illuminate\Support\Facades\DB;

/**
 * In-app delivery: the notification record itself is what the recipient's
 * client reads. Idempotent per (recipient, dedupe key), so a duplicated event
 * or retried listener never produces a second notification.
 */
class InAppNotificationChannel implements NotificationChannel
{
    public function deliver(NotificationIntent $intent, array $recipientUserIds): void
    {
        $now = now();

        $rows = array_map(fn (int $userId) => [
            'company_id' => $intent->companyId,
            'recipient_user_id' => $userId,
            'event_type' => $intent->eventType,
            'title' => $intent->title,
            'body' => $intent->body,
            'source_type' => $intent->sourceType,
            'source_id' => $intent->sourceId,
            'dedupe_key' => $intent->dedupeKey,
            'created_at' => $now,
        ], $recipientUserIds);

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table((new UserNotification)->getTable())->insertOrIgnore($chunk);
        }
    }
}
