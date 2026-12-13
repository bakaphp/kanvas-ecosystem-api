<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Actions;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Jobs\ProcessLeadCampaignJob;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;

/**
 * Sends a finished campaign again to the recipients whose send certainly never left: failed with no
 * delivery in the ledger, or whose deliveries all failed or were skipped. One that may have reached the
 * provider (accepted, sending, or an outcome lost as unknown) is left alone and returned: a second send
 * would be a second email to that person.
 */
class RetryCampaignAction
{
    private const array FINISHED = [CampaignStatusEnum::SENT->value, CampaignStatusEnum::FAILED->value];

    public function __construct(
        private readonly Campaign $campaign,
    ) {
    }

    /**
     * @return array{retried: int, left_alone: Collection<int, CampaignRecipient>}
     */
    public function execute(): array
    {
        if (! in_array($this->campaign->status, self::FINISHED, true)) {
            throw new ValidationException('Only a campaign that has finished sending can be retried.');
        }

        $failed = $this->campaign->recipients()
            ->where('status', CampaignRecipientStatusEnum::FAILED->value)
            ->where('is_deleted', 0)
            ->with('people')
            ->get();
        $mayHaveLeft = $this->mayHaveLeft($failed->modelKeys());
        [$leftAlone, $retry] = $failed->partition(
            static fn (CampaignRecipient $recipient): bool => in_array($recipient->getId(), $mayHaveLeft, true)
        );

        if ($retry->isEmpty()) {
            return ['retried' => 0, 'left_alone' => $leftAlone->values()];
        }

        DB::connection('crm')->transaction(function () use ($retry): void {
            /** @var Campaign $campaign */
            $campaign = Campaign::query()->whereKey($this->campaign->getId())->lockForUpdate()->firstOrFail();
            if (! in_array($campaign->status, self::FINISHED, true)) {
                throw new ValidationException('Only a campaign that has finished sending can be retried.');
            }

            CampaignRecipient::query()
                ->whereKey($retry->modelKeys())
                ->where('status', CampaignRecipientStatusEnum::FAILED->value)
                ->update(['status' => CampaignRecipientStatusEnum::PENDING->value, 'reason' => null]);

            $campaign->syncCounts();
            $campaign->status = CampaignStatusEnum::SENDING->value;
            $campaign->saveOrFail();
        });

        ProcessLeadCampaignJob::dispatch($this->campaign->app, $this->campaign->refresh());

        return ['retried' => $retry->count(), 'left_alone' => $leftAlone->values()];
    }

    /**
     * @param list<int> $recipientIds
     * @return list<int> the recipients with a delivery that may have reached the provider, or is still queued to
     */
    private function mayHaveLeft(array $recipientIds): array
    {
        if ($recipientIds === []) {
            return [];
        }

        $mayLeave = array_map(
            static fn (DeliveryStatusEnum $status): string => $status->value,
            array_filter(
                DeliveryStatusEnum::cases(),
                static fn (DeliveryStatusEnum $status): bool => $status->mayHaveReachedTheProvider()
                    || $status === DeliveryStatusEnum::PENDING,
            ),
        );

        return Delivery::query()
            ->join('communication_requests', 'communication_requests.id', '=', 'communication_deliveries.request_id')
            ->whereIn('communication_requests.campaign_recipient_id', $recipientIds)
            ->whereIn('communication_deliveries.status', $mayLeave)
            ->distinct()
            ->pluck('communication_requests.campaign_recipient_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
    }
}
