<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Actions;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Campaigns\Jobs\ProcessCampaignJob;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Throwable;

/**
 * Sends a finished campaign again to the recipients whose send certainly never left: failed, or left
 * unconfirmed by a worker that died mid-send, with no delivery in the ledger or with deliveries that all
 * failed or were skipped. One that may have reached the provider (accepted, sending, or an outcome lost
 * as unknown) is left alone and returned: a second send would be a second email to that person.
 */
class RetryCampaignAction
{
    private const array FINISHED = [CampaignStatusEnum::SENT->value, CampaignStatusEnum::FAILED->value];

    private const array RETRY_CANDIDATES = [
        CampaignRecipientStatusEnum::FAILED->value,
        CampaignRecipientStatusEnum::UNCONFIRMED->value,
    ];

    public function __construct(
        private readonly Campaign $campaign,
    ) {
    }

    /**
     * @return array{retried: int, left_alone: Collection<int, CampaignRecipient>}
     */
    public function execute(): array
    {
        // Who is safe to resend is read under the lock: read before it, a second retry could act on a
        // ledger the first one's sends have since changed.
        [$retry, $leftAlone, $previousStatus] = DB::connection('crm')->transaction(function (): array {
            /** @var Campaign $campaign */
            $campaign = Campaign::query()->whereKey($this->campaign->getId())->lockForUpdate()->firstOrFail();
            // A user email has no delivery in the ledger, so every failed row would read as "never left"
            // and go out again with no new approval.
            if ($campaign->recipient_type === RecipientTypeEnum::USER) {
                throw new ValidationException(
                    'A campaign to the app users is never retried in bulk. Resend it to one named user instead.'
                );
            }

            if (! in_array($campaign->status, self::FINISHED, true)) {
                throw new ValidationException('Only a campaign that has finished sending can be retried.');
            }

            $candidates = $campaign->recipients()
                ->whereIn('status', self::RETRY_CANDIDATES)
                ->where('is_deleted', 0)
                ->with('people')
                ->get();
            $mayHaveLeft = $this->mayHaveLeft($candidates->modelKeys());
            [$leftAlone, $retry] = $candidates->partition(
                static fn (CampaignRecipient $recipient): bool => in_array($recipient->getId(), $mayHaveLeft, true)
            );

            $previousStatus = $campaign->status;
            if ($retry->isNotEmpty()) {
                CampaignRecipient::query()
                    ->whereKey($retry->modelKeys())
                    ->update([
                        'status' => CampaignRecipientStatusEnum::PENDING->value,
                        'reason' => null,
                        'attempted_at' => null,
                    ]);

                $campaign->syncCounts();
                // A scheduled launch whose job never reached the queue keeps its send time, and stays
                // cancellable until then.
                $campaign->status = $this->sendsLater($campaign)
                    ? CampaignStatusEnum::SCHEDULED->value
                    : CampaignStatusEnum::SENDING->value;
                $campaign->saveOrFail();
            }

            return [$retry, $leftAlone, $previousStatus];
        });

        if ($retry->isEmpty()) {
            return ['retried' => 0, 'left_alone' => $leftAlone->values()];
        }

        try {
            $campaign = $this->campaign->refresh();
            $job = new ProcessCampaignJob($campaign->app, $campaign);
            if ($this->sendsLater($campaign)) {
                $job->delay($campaign->scheduled_at);
            }

            app(Dispatcher::class)->dispatch($job);
        } catch (Throwable $e) {
            $this->putBack($retry, $previousStatus);

            throw $e;
        }

        return ['retried' => $retry->count(), 'left_alone' => $leftAlone->values()];
    }

    private function sendsLater(Campaign $campaign): bool
    {
        return $campaign->scheduled_at !== null && $campaign->scheduled_at->isFuture();
    }

    /**
     * The job never reached the queue: nothing will send the pending rows, and a campaign left
     * `sending` could not be retried again. Back to how it was, statuses and reasons included.
     *
     * @param Collection<int, CampaignRecipient> $retry
     */
    private function putBack(Collection $retry, string $previousStatus): void
    {
        DB::connection('crm')->transaction(function () use ($retry, $previousStatus): void {
            /** @var Campaign $campaign */
            $campaign = Campaign::query()->whereKey($this->campaign->getId())->lockForUpdate()->firstOrFail();

            // A retry back to `scheduled` can be cancelled before the dispatch fails; the cancel stands.
            if ($campaign->status === CampaignStatusEnum::CANCELLED->value) {
                return;
            }

            $byPreviousState = $retry->groupBy(
                static fn (CampaignRecipient $recipient): string => $recipient->status . '|' . $recipient->reason
            );
            foreach ($byPreviousState as $rows) {
                CampaignRecipient::query()
                    ->whereKey($rows->modelKeys())
                    ->where('status', CampaignRecipientStatusEnum::PENDING->value)
                    ->update([
                        'status' => $rows->first()->status,
                        'reason' => $rows->first()->reason,
                    ]);
            }

            // People appended while the campaign was back to `scheduled` have no job either.
            $campaign->recipients()
                ->where('status', CampaignRecipientStatusEnum::PENDING->value)
                ->update(['status' => CampaignRecipientStatusEnum::FAILED->value, 'reason' => 'not_queued']);

            $campaign->syncCounts();
            $campaign->status = $previousStatus;
            $campaign->saveOrFail();
        });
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
