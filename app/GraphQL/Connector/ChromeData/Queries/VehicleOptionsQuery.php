<?php

declare(strict_types=1);

namespace App\GraphQL\Connector\ChromeData\Queries;

use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\ChromeData\Services\VehicleOptionsService;
use Kanvas\Inventory\Channels\Models\Channels;
use Kanvas\Inventory\Variants\Models\Variants;

final class VehicleOptionsQuery
{
    /**
     * @param array{channel_id: string, vin: string} $request
     *
     * @return list<array{name: string, items: list<string>}>
     */
    public function __invoke(mixed $root, array $request): array
    {
        $app = app(Apps::class);
        $channel = Channels::getByUuid($request['channel_id'], $app);
        $variant = Variants::query()
            ->fromApp($app)
            ->fromCompany($channel->company)
            ->notDeleted()
            ->where('sku', $request['vin'])
            ->whereHas('variantChannels', fn ($query) => $query
                ->where('channels_id', $channel->getId())
                ->where('is_published', true)
                ->where('is_deleted', 0))
            ->first();

        return $variant === null
            ? []
            : collect(VehicleOptionsService::forVin($app, $channel->company, (string) $variant->sku))
                ->map(fn (array $items, string $name): array => ['name' => $name, 'items' => $items])
                ->values()
                ->all();
    }
}
