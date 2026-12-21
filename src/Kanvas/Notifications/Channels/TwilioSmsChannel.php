<?php

declare(strict_types=1);

namespace Kanvas\Notifications\Channels;

/**
 * A notification already queued carries this class name, and the worker resolves its channel by
 * it, so the name has to keep resolving.
 *
 * @deprecated use SmsChannel
 */
class TwilioSmsChannel extends SmsChannel
{
}
