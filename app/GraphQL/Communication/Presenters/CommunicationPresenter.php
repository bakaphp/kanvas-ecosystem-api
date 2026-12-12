<?php

declare(strict_types=1);

namespace App\GraphQL\Communication\Presenters;

use Kanvas\Communication\Connections\Models\Connection;
use Kanvas\Communication\Messages\DataTransferObject\Operation;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Communication\Messages\Models\DeliveryEvent;
use Kanvas\Communication\Messages\Models\Request;
use Kanvas\Communication\Reports\DataTransferObject\ReportFilter;

/**
 * Shapes the ledger for the schema: status columns are enums on the models and strings in the API.
 */
final class CommunicationPresenter
{
    public static function operation(Operation $operation): array
    {
        return [
            'id' => $operation->id(),
            'status' => $operation->status(),
            'deliveries' => $operation->deliveries()
                ->loadMissing('connection.channelDefaults')
                ->map(fn (Delivery $delivery): array => self::delivery($delivery))
                ->all(),
        ];
    }

    public static function delivery(Delivery $delivery): array
    {
        return [
            'id' => $delivery->getId(),
            'channel' => $delivery->channel->value,
            'provider' => $delivery->provider,
            'connection' => $delivery->connection !== null ? self::connection($delivery->connection) : null,
            'to_address' => $delivery->to_address,
            'status' => $delivery->status->value,
            'external_id' => $delivery->external_id,
            'error_code' => $delivery->error_code,
            'error' => $delivery->error,
            'warnings' => $delivery->warnings,
            'attempts' => (int) $delivery->attempts,
            'accepted_at' => $delivery->accepted_at,
            'last_event_at' => $delivery->last_event_at,
            'delivered_at' => $delivery->delivered_at,
            'opened_at' => $delivery->opened_at,
            'clicked_at' => $delivery->clicked_at,
            'bounced_at' => $delivery->bounced_at,
            'complained_at' => $delivery->complained_at,
            'unsubscribed_at' => $delivery->unsubscribed_at,
            'open_count' => (int) $delivery->open_count,
            'click_count' => (int) $delivery->click_count,
            'created_at' => $delivery->created_at,
            'request' => $delivery->relationLoaded('request') && $delivery->request !== null
                ? self::request($delivery->request)
                : null,
            'events' => $delivery->relationLoaded('events')
                ? $delivery->events->map(fn (DeliveryEvent $event): array => [
                    'id' => $event->getId(),
                    'provider_status' => $event->provider_status,
                    'error_code' => $event->error_code,
                    'error' => $event->error,
                    'occurred_at' => $event->occurred_at,
                    'created_at' => $event->created_at,
                ])->all()
                : null,
        ];
    }

    public static function request(Request $request): array
    {
        return [
            'id' => $request->getId(),
            'kind' => $request->kind->value,
            'subject' => $request->content['subject'] ?? null,
            'tag' => $request->tag,
            'channels' => (array) $request->channels,
            'person' => $request->people,
            'lead' => $request->lead,
            'campaign' => $request->campaign,
            'sender' => $request->user,
            'entity_type' => ReportFilter::entityKey($request->entity_type),
            'entity_id' => $request->entity_id,
            'created_at' => $request->created_at,
        ];
    }

    public static function connection(Connection $connection): array
    {
        return [
            'id' => $connection->getId(),
            'uuid' => $connection->uuid,
            'provider' => $connection->provider,
            'account_key' => $connection->account_key,
            'label' => $connection->label,
            'channels' => $connection->carriedChannels(),
            'setup_status' => $connection->setup_status->value,
            'health' => $connection->health,
            'enabled' => $connection->enabled,
            'default_for' => $connection->channelDefaults->pluck('channel')->sort()->values()->all(),
            'last_error' => $connection->last_error,
            'last_probed_at' => $connection->last_probed_at,
        ];
    }
}
