<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Support;

use Kanvas\Connectors\HubSpot\Enums\ObjectTypeEnum;

/**
 * Turns a batch of HubSpot events into one sync per object. HubSpot sends an event per changed
 * property, in no order, sometimes twice; the sync re-reads the object, so all that matters per object
 * is which kinds of event arrived.
 */
final class HubSpotEvents
{
    /**
     * Kinds whose meaning a re-read alone can't recover: they're always kept, even when our own write
     * caused them.
     */
    private const array LIFECYCLE = ['deletion', 'restore', 'merge', 'privacydeletion', 'associationchange'];

    /**
     * @param list<array<string, mixed>> $events
     * @param string|null $appId the HubSpot app the account connected through, to drop our own writes
     * @return list<array{type: ObjectTypeEnum, id: string, events: list<array<string, mixed>>}>
     */
    public static function byObject(array $events, ?string $appId): array
    {
        $objects = [];

        foreach ($events as $event) {
            $type = ObjectTypeEnum::fromEvent($event);
            $id = self::objectId($event);

            if ($type === null || $id === '' || self::isOwnWrite($event, $appId)) {
                continue;
            }

            $key = $type->value . ':' . $id;
            $objects[$key] ??= ['type' => $type, 'id' => $id, 'events' => []];
            $objects[$key]['events'][] = $event;
        }

        return array_values($objects);
    }

    /**
     * The events whose meaning a re-read can't recover, to keep with an object retried later.
     *
     * @param list<array<string, mixed>> $events
     * @return list<array<string, mixed>>
     */
    public static function lifecycle(array $events): array
    {
        return array_values(array_filter(
            $events,
            fn (array $event): bool => in_array(self::kind($event), self::LIFECYCLE, true)
        ));
    }

    /**
     * The kind of an event, without its object: `deletion`, `propertychange`, `merge`...
     *
     * @param array<string, mixed> $event
     */
    public static function kind(array $event): string
    {
        $subscription = strtolower((string) ($event['subscriptionType'] ?? ''));
        $dot = strrpos($subscription, '.');

        return $dot === false ? $subscription : substr($subscription, $dot + 1);
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    public static function has(array $events, string $kind): bool
    {
        return self::first($events, $kind) !== null;
    }

    /**
     * @param list<array<string, mixed>> $events
     * @return array<string, mixed>|null
     */
    public static function first(array $events, string $kind): ?array
    {
        foreach ($events as $event) {
            if (self::kind($event) === $kind) {
                return $event;
            }
        }

        return null;
    }

    /**
     * An association change names no `objectId`: the record it belongs to is `fromObjectId`, when the
     * association starts from the subscription's object (`DEAL_TO_CONTACT` on `deal.associationChange`).
     *
     * @param array<string, mixed> $event
     */
    private static function objectId(array $event): string
    {
        if (! isset($event['fromObjectId'])) {
            return (string) ($event['primaryObjectId'] ?? $event['objectId'] ?? '');
        }

        $object = strtoupper((string) strstr((string) ($event['subscriptionType'] ?? ''), '.', true));
        $association = strtoupper((string) ($event['associationType'] ?? ''));

        $startsFromObject = $object !== '' && str_starts_with($association, $object . '_TO_');

        return $startsFromObject ? (string) $event['fromObjectId'] : '';
    }

    /**
     * A creation or property change our own app made: syncing it back would only rewrite what Kanvas
     * already holds. The sync would make it a no-op anyway; this just saves the HubSpot read.
     *
     * @param array<string, mixed> $event
     */
    private static function isOwnWrite(array $event, ?string $appId): bool
    {
        if ($appId === null || in_array(self::kind($event), self::LIFECYCLE, true)) {
            return false;
        }

        $source = (string) ($event['sourceId'] ?? '');

        return strtoupper((string) ($event['changeSource'] ?? '')) === 'INTEGRATION'
            && ($source === $appId || str_ends_with($source, ':' . $appId));
    }
}
