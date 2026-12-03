<?php

declare(strict_types=1);

namespace Kanvas\Notifications\Interfaces;

/**
 * An entity a mobile push can deep-link into. The base notification merges what it returns into the
 * push/expo payload, so no notification has to remember to add it. Keys a notification sets itself win.
 */
interface ProvidesPushDeepLinkData
{
    /**
     * @return array<string, int|string|null>
     */
    public function pushDeepLinkData(): array;
}
