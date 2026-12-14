<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Support;

use Kanvas\Connectors\HubSpot\Actions\UpdateHubSpotConnectionAction;
use Kanvas\Connectors\HubSpot\Enums\ConnectionConfigEnum;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;

/**
 * Work a queued job gave up on, kept on the connection row until the next reconciler run takes it.
 * The reconciler's watermark moves on once a run has queued its work, so without this a job that ran
 * out of tries would never be retried. An entry carries the account it was made for and is dropped
 * when the company has since connected another one.
 */
final class HubSpotRetries
{
    private const int MAX = 500;

    public function __construct(
        private readonly IntegrationsCompany $integrationCompany,
        private readonly int $hubId,
    ) {
    }

    /**
     * @param array{type?: string, archive?: string, id: string, events?: list<array<string, mixed>>} $item
     */
    public function add(array $item): void
    {
        new UpdateHubSpotConnectionAction(
            $this->integrationCompany,
            function (array $config) use ($item): array {
                if (HubSpotConnections::hubIdIn($config) !== $this->hubId) {
                    return [];
                }

                $key = ($item['type'] ?? $item['archive'] ?? '') . ':' . $item['id'];
                $items = self::itemsOf($config);
                $items[$key] = [...$item, 'hub' => $this->hubId];

                return [ConnectionConfigEnum::RETRIES->value => array_slice($items, -self::MAX, preserve_keys: true)];
            }
        )->execute();
    }

    /**
     * Takes every entry made for the account the row is connected to now, and empties the list.
     *
     * @return list<array<string, mixed>>
     */
    public function take(): array
    {
        $taken = [];

        new UpdateHubSpotConnectionAction(
            $this->integrationCompany,
            function (array $config) use (&$taken): array {
                $taken = array_values(array_filter(
                    self::itemsOf($config),
                    fn (array $item): bool => (int) ($item['hub'] ?? 0) === HubSpotConnections::hubIdIn($config)
                ));

                return [ConnectionConfigEnum::RETRIES->value => []];
            }
        )->execute();

        return $taken;
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, array<string, mixed>>
     */
    private static function itemsOf(array $config): array
    {
        $items = $config[ConnectionConfigEnum::RETRIES->value] ?? [];

        return is_array($items) ? array_filter($items, 'is_array') : [];
    }
}
