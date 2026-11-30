<?php

namespace App\Domain\Notification\Services;

use App\Domain\Identity\Models\User;
use App\Domain\Notification\Contracts\NotificationChannel;
use App\Domain\Notification\Support\NotificationIntent;

/**
 * Fans a notification intent out to every enabled delivery channel. Recipients
 * are re-validated here against the intent's company so that no caller can
 * notify a user of another company (tenant isolation at the sink).
 */
class NotificationDispatcher
{
    /**
     * @param  iterable<NotificationChannel>  $channels
     */
    public function __construct(private readonly iterable $channels) {}

    /**
     * @param  list<int>  $recipientUserIds
     * @return int number of recipients the intent was delivered to
     */
    public function dispatch(NotificationIntent $intent, array $recipientUserIds): int
    {
        $recipientUserIds = array_values(array_unique(array_map('intval', $recipientUserIds)));

        if ($recipientUserIds === []) {
            return 0;
        }

        $eligible = User::query()
            ->where('company_id', $intent->companyId)
            ->where('status', 'active')
            ->whereIn('id', $recipientUserIds)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($eligible === []) {
            return 0;
        }

        foreach ($this->channels as $channel) {
            $channel->deliver($intent, $eligible);
        }

        return count($eligible);
    }
}
