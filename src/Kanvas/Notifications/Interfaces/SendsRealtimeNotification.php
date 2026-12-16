<?php

declare(strict_types=1);

namespace Kanvas\Notifications\Interfaces;

use Kanvas\Notifications\Events\RealtimeNotificationEvent;
use Kanvas\Notifications\Models\Notifications;
use Kanvas\Users\Models\Users;

/**
 * Raised by the database channel once the row is stored, so the payload can carry the row id and
 * the unread total that already counts it.
 */
interface SendsRealtimeNotification
{
    /**
     * @return list<RealtimeNotificationEvent>
     */
    public function toRealtime(Users $notifiable, Notifications $stored): array;
}
