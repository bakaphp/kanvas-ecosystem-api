<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Concerns;

use Illuminate\Support\Facades\Broadcast;

trait SwitchesBroadcaster
{
    /**
     * The local `.env` and CI disagree on the driver, and the manager keeps the one it already built.
     */
    protected function useBroadcaster(string $driver): void
    {
        config([
            'broadcasting.default' => $driver,
            'broadcasting.connections.pusher.key' => 'test-key',
            'broadcasting.connections.pusher.secret' => 'test-secret',
            'broadcasting.connections.pusher.app_id' => '1',
        ]);
        Broadcast::purge();
    }
}
