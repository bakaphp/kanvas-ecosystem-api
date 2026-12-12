<?php

declare(strict_types=1);

namespace App\GraphQL\Communication\Loaders;

use App\GraphQL\Communication\Presenters\CommunicationPresenter;
use GraphQL\Deferred;
use Illuminate\Database\Eloquent\Collection;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;

/**
 * Each recipient's latest delivery, for a page of recipients in one query: a retried send is a new
 * delivery for the same slot.
 */
final class CampaignRecipientDeliveryLoader
{
    /**
     * @var array<int, CampaignRecipient>
     */
    private array $pending = [];

    /**
     * @var array<int, array|null>
     */
    private array $loaded = [];

    /**
     * @param int|null $onlySentBy the teammate whose sends alone this user may see
     */
    public function __construct(private readonly ?int $onlySentBy = null)
    {
    }

    public function load(CampaignRecipient $recipient): Deferred
    {
        $this->pending[$recipient->getId()] = $recipient;

        return new Deferred(function () use ($recipient): ?array {
            if ($this->pending !== []) {
                $this->resolve();
            }

            return $this->loaded[$recipient->getId()] ?? null;
        });
    }

    private function resolve(): void
    {
        $recipients = $this->pending;
        $this->pending = [];

        $deliveries = Delivery::query()
            ->select('communication_deliveries.*', 'communication_requests.campaign_recipient_id')
            ->join('communication_requests', 'communication_requests.id', '=', 'communication_deliveries.request_id')
            ->whereIn('communication_requests.campaign_recipient_id', array_keys($recipients))
            ->where('communication_deliveries.is_deleted', 0)
            ->when(
                $this->onlySentBy !== null,
                fn ($query) => $query->where('communication_requests.users_id', $this->onlySentBy)
            )
            ->orderByDesc('communication_deliveries.id')
            ->get();

        $latest = [];

        foreach ($deliveries as $delivery) {
            $recipient = $recipients[(int) $delivery->getAttribute('campaign_recipient_id')];

            // A slot names the send of its own tenant only, whatever id a request carries.
            if (isset($latest[$recipient->getId()])
                || (int) $delivery->apps_id !== (int) $recipient->apps_id
                || (int) $delivery->companies_id !== (int) $recipient->companies_id) {
                continue;
            }

            $latest[$recipient->getId()] = $delivery;
        }

        new Collection(array_values($latest))->load([
            'connection.channelDefaults',
            'events' => fn ($events) => $events->orderBy('id'),
        ]);

        foreach (array_keys($recipients) as $recipientId) {
            $this->loaded[$recipientId] = isset($latest[$recipientId])
                ? CommunicationPresenter::delivery($latest[$recipientId])
                : null;
        }
    }
}
