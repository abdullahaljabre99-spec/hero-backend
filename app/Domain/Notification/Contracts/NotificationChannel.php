<?php

namespace App\Domain\Notification\Contracts;

use App\Domain\Notification\Support\NotificationIntent;

/**
 * A delivery channel. In-app is the first (and only required) channel; e-mail,
 * push or SMS are added later as further implementations tagged
 * `notification.channels`, without touching any module that raises intents.
 */
interface NotificationChannel
{
    /**
     * @param  list<int>  $recipientUserIds  already authorized, same-company recipients
     */
    public function deliver(NotificationIntent $intent, array $recipientUserIds): void;
}
