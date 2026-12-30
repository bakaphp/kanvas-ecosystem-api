<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Sentry\Enums;

enum ConfigurationEnum: string
{
    /** The Internal Integration's Client Secret, stored encrypted. Every delivery is signed with it. */
    case CLIENT_SECRET = 'sentry_client_secret';

    /** The lowest issue level that becomes a signal (`IssueLevelEnum`). */
    case MIN_LEVEL = 'sentry_min_level';

    /** How many issues a day become signals for the company; the rest are skipped. */
    case DAILY_SIGNAL_CAP = 'sentry_daily_signal_cap';
}
