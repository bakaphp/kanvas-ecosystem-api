<?php

declare(strict_types=1);

namespace Kanvas\Broadcasting;

use Illuminate\Broadcasting\BroadcastException;

/**
 * Pusher's own API was down (5xx) or unreachable after the retries. A live update was lost, the data is
 * not: nothing on our side to fix, so it is logged rather than reported.
 */
class PusherUnavailableException extends BroadcastException
{
}
