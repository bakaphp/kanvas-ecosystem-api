<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Events\Support;

use Baka\Support\Str;
use Kanvas\HumanResources\Meetings\Models\Meeting;

/**
 * The one place a meeting's channel names are assembled, so the publisher and what a client is told
 * to subscribe to (`Meeting.broadcast_channel`) cannot drift apart.
 *
 * Both are public channels, like every other channel of this API: what keeps them to their reader is
 * a name made of uuids nobody else is handed, and a payload that carries no content.
 */
final class MeetingBroadcastChannel
{
    public const string STATUS_EVENT = 'meeting.status';

    public static function forMeeting(Meeting $meeting): string
    {
        return Str::sanitizeChannelName('meeting-' . $meeting->uuid);
    }

    /**
     * Every meeting of one owner in one company: what a list of meetings listens to. Null for a
     * meeting whose owner no longer exists.
     */
    public static function forOwner(Meeting $meeting): ?string
    {
        $owner = $meeting->user;

        return $owner !== null
            ? self::forUser((string) $owner->uuid, (int) $meeting->apps_id, (int) $meeting->companies_id)
            : null;
    }

    public static function forUser(string $userUuid, int $appId, int $companyId): string
    {
        return Str::sanitizeChannelName('meetings-app-' . $appId . '-company-' . $companyId . '-user-' . $userUuid);
    }
}
