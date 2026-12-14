<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\HubSpot\Actions\SyncHubSpotActivityAction;
use Kanvas\Connectors\HubSpot\Actions\SyncHubSpotCompanyAction;
use Kanvas\Connectors\HubSpot\Actions\SyncHubSpotContactAction;
use Kanvas\Connectors\HubSpot\Actions\SyncHubSpotDealAction;
use Kanvas\Connectors\HubSpot\Enums\ObjectTypeEnum;
use Kanvas\Connectors\HubSpot\Enums\SyncStateEnum;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnection;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnections;
use Kanvas\Connectors\HubSpot\Support\HubSpotEvents;
use Kanvas\Connectors\HubSpot\Support\HubSpotRetries;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Throwable;

/**
 * Syncs one HubSpot object into Kanvas. One object at a time, under a lock: HubSpot delivers up to ten
 * requests at once per account and may repeat events, and two concurrent creates of one deal would
 * make two leads. The object is always re-read, so stale or out-of-order events don't matter.
 */
final class SyncHubSpotObjectJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    private const int LOCK_SECONDS = 120;

    private const int SETUP_RELEASE_SECONDS = 30;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 30, 120, 600];

    /**
     * @param list<array<string, mixed>> $events
     */
    public function __construct(
        public readonly IntegrationsCompany $integrationCompany,
        public readonly Apps $app,
        public readonly int $hubId,
        public readonly string $objectTypeId,
        public readonly string $objectId,
        public readonly array $events = [],
    ) {
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->app);

        $integrationCompany = $this->integrationCompany->refresh();
        $state = $integrationCompany->getSyncState();

        // Events that arrive while setup runs wait for pipelines and statuses to exist.
        if ($state === SyncStateEnum::SETTING_UP->value) {
            $this->release(self::SETUP_RELEASE_SECONDS);

            return;
        }

        $type = ObjectTypeEnum::tryFrom($this->objectTypeId);
        $current = $state === SyncStateEnum::SYNCED->value
            && HubSpotConnections::stillOn($integrationCompany, $this->hubId);

        if (! $current || $type === null) {
            return;
        }

        $connection = HubSpotConnection::of($integrationCompany);
        $lockKey = sprintf('hubspot-object:%d:%s:%s', $connection->hubId(), $type->value, $this->objectId);
        $id = $this->objectId;

        Cache::lock($lockKey, self::LOCK_SECONDS)
            ->block(self::LOCK_SECONDS + 5, fn () => match ($type) {
                ObjectTypeEnum::DEAL => new SyncHubSpotDealAction($connection, $id, $this->events)->execute(),
                ObjectTypeEnum::CONTACT => new SyncHubSpotContactAction($connection, $id, $this->events)->execute(),
                ObjectTypeEnum::COMPANY => new SyncHubSpotCompanyAction($connection, $id, $this->events)->execute(),
                default => new SyncHubSpotActivityAction($connection, $type, $id)->execute(),
            });
    }

    /**
     * Out of tries, the object waits for the next reconciler run, which the watermark alone would no
     * longer bring back: its change is older than the window by then.
     */
    public function failed(Throwable $exception): void
    {
        new HubSpotRetries($this->integrationCompany, $this->hubId)->add([
            'type' => $this->objectTypeId,
            'id' => $this->objectId,
            'events' => HubSpotEvents::lifecycle($this->events),
        ]);
    }
}
