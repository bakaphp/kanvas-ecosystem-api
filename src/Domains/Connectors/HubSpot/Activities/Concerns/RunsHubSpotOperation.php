<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Activities\Concerns;

use Kanvas\Connectors\HubSpot\Exceptions\HubSpotConnectionLostException;
use Kanvas\Connectors\HubSpot\Exceptions\HubSpotNotSyncableException;

/**
 * A record HubSpot can't take as it is, or a connection the customer has to renew, is an expected
 * outcome: the run is marked FAILED with the reason, and nothing reaches Sentry. Anything else is a
 * fault and is left to executeIntegration, which reports it; the hourly reconciler retries it.
 */
trait RunsHubSpotOperation
{
    /**
     * @param callable(): array<string, mixed> $operation
     * @return array<string, mixed>
     */
    protected function runHubSpot(callable $operation): array
    {
        try {
            return $operation();
        } catch (HubSpotNotSyncableException|HubSpotConnectionLostException $e) {
            return $this->failWorkflow(['message' => $e->getMessage()]);
        }
    }
}
