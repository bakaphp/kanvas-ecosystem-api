<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Enums;

/**
 * Where a connection is, kept in the integration row's config as `sync_state`. Only SYNCED rows are
 * ACTIVE, so rules, imports and the onboarding step wait for it.
 */
enum SyncStateEnum: string
{
    case AWAITING_CONSENT = 'awaiting_consent';
    case SETTING_UP = 'setting_up';
    case SYNCED = 'synced';
    case SETUP_FAILED = 'setup_failed';
    case NEEDS_RECONNECT = 'needs_reconnect';
}
