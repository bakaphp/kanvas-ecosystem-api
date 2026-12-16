<?php

declare(strict_types=1);

namespace Kanvas\Notifications\Interfaces;

use Baka\Users\Contracts\UserInterface;
use Kanvas\Notifications\Events\RealtimeNotificationEvent;
use Kanvas\Notifications\Models\Notifications;

/**
 * Raised by the database channel once the row is stored, so the payload can carry the row id and
 * the unread total that already counts it.
 */
interface SendsRealtimeNotification
{
    /**
     * @return list<RealtimeNotificationEvent>
     */
    public function toRealtime(UserInterface $notifiable, Notifications $stored): array;
}
