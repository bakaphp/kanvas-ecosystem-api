<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Support;

use Kanvas\Connectors\HubSpot\Enums\ObjectTypeEnum;

final class HubSpotAssociations
{
    /**
     * The ids of the `$to` records associated with one record, every page, in id order.
     *
     * @return list<string>
     */
    public static function ids(
        HubSpotClient $client,
        ObjectTypeEnum $from,
        string $id,
        ObjectTypeEnum $to
    ): array {
        $associations = $client->all(
            sprintf('/crm/v4/objects/%s/%s/associations/%s', $from->apiName(), rawurlencode($id), $to->apiName())
        );

        return self::sorted(array_map(
            fn (array $association): string => (string) ($association['toObjectId'] ?? ''),
            $associations
        ));
    }

    /**
     * Distinct, non-empty, in id order: the lowest id is the record a sync picks first.
     *
     * @param list<string> $ids
     * @return list<string>
     */
    public static function sorted(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        sort($ids, SORT_NATURAL);

        return $ids;
    }
}
