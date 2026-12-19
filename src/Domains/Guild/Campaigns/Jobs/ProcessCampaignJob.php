<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Campaigns\Actions\FinishCampaignAction;
use Kanvas\Guild\Campaigns\Actions\RecountCampaignTotalsAction;
use Kanvas\Guild\Campaigns\Delivery\CampaignDelivery;
use Kanvas\Guild\Campaigns\Delivery\LeadPeopleCampaignDelivery;
use Kanvas\Guild\Campaigns\Delivery\UserCampaignDelivery;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Campaigns\Events\CampaignPausedForContentChange;
use Kanvas\Guild\Campaigns\Exceptions\CampaignContentMismatch;
use Kanvas\Guild\Campaigns\Exceptions\CampaignTransportUnavailable;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Support\CampaignClaims;
use Kanvas\Guild\Campaigns\Support\CampaignHeartbeat;
use Kanvas\Guild\Campaigns\Support\CampaignPace;
use Throwable;

class ProcessCampaignJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    private const int RUN_BUDGET_SECONDS = 3000;
    private const int USER_BATCH_SIZE = 25;
    private const int LEAD_PEOPLE_BATCH_SIZE = 100;
    private const int RECOUNT_EVERY_SECONDS = 15;

    public int $timeout = 3600;

    public function __construct(
        public readonly Apps $app,
        public readonly Campaign $campaign,
    ) {
        if ($campaign->recipient_type === RecipientTypeEnum::USER) {
            $this->onQueue('campaigns');
        }
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->app);

        $campaign = $this->campaign->refresh();

        if (! $this->startSending($campaign)) {
            return;
        }

        $isUserCampaign = $campaign->recipient_type === RecipientTypeEnum::USER;
        $batchSize = $isUserCampaign ? self::USER_BATCH_SIZE : self::LEAD_PEOPLE_BATCH_SIZE;
        $delivery = $this->deliveryFor($campaign, $isUserCampaign);
        $startedAt = time();
        $recountedAt = $startedAt;

        while (true) {
            CampaignHeartbeat::beat($campaign);

            if ($campaign->refresh()->status !== CampaignStatusEnum::SENDING->value) {
                CampaignHeartbeat::stop($campaign);
                new RecountCampaignTotalsAction($campaign)->execute();

                return;
            }

            if (time() - $startedAt >= self::RUN_BUDGET_SECONDS) {
                $this->continueAt($campaign, Carbon::now());

                return;
            }

            $pace = $isUserCampaign ? new CampaignPace($this->app) : null;
            $granted = $pace?->grant($batchSize) ?? $batchSize;

            if ($granted === 0) {
                $this->continueAt($campaign, $pace->nextWindow());

                return;
            }

            $claimed = CampaignClaims::claim($campaign, $granted);

            if ($claimed->isEmpty()) {
                $pace?->refund($granted);

                break;
            }

            try {
                $sent = $delivery->deliver($claimed);
            } catch (CampaignTransportUnavailable $unavailable) {
                $pace?->refund($granted - $unavailable->sent);
                $this->continueAt($campaign, Carbon::now()->addMinutes(5));

                return;
            } catch (CampaignContentMismatch) {
                CampaignClaims::release($claimed);
                $pace?->refund($granted);
                $this->pauseForContentChange($campaign);

                return;
            }

            $pace?->refund($granted - $sent);

            // The admin's progress bar reads these columns, and the stuck sweep reads the row's updated_at.
            if (time() - $recountedAt >= self::RECOUNT_EVERY_SECONDS) {
                new RecountCampaignTotalsAction($campaign)->execute();
                $recountedAt = time();
            }
        }

        new FinishCampaignAction($campaign)->execute();
        CampaignHeartbeat::stop($campaign);
    }

    public function failed(Throwable $exception): void
    {
        if ($this->campaign->recipient_type === RecipientTypeEnum::USER) {
            return;
        }

        $this->campaign->failPendingRecipients('job_failed');
    }

    private function startSending(Campaign $campaign): bool
    {
        if ($campaign->status === CampaignStatusEnum::SCHEDULED->value) {
            if ($campaign->recipient_type === RecipientTypeEnum::USER && $campaign->scheduled_at?->isFuture()) {
                $this->continueAt($campaign, $campaign->scheduled_at);

                return false;
            }

            Campaign::query()
                ->whereKey($campaign->getId())
                ->where('status', CampaignStatusEnum::SCHEDULED->value)
                ->update(['status' => CampaignStatusEnum::SENDING->value]);
            $campaign->refresh();
        }

        return $campaign->status === CampaignStatusEnum::SENDING->value;
    }

    private function deliveryFor(Campaign $campaign, bool $isUserCampaign): CampaignDelivery
    {
        return $isUserCampaign
            ? new UserCampaignDelivery($campaign)
            : new LeadPeopleCampaignDelivery($campaign);
    }

    private function continueAt(Campaign $campaign, Carbon $at): void
    {
        new RecountCampaignTotalsAction($campaign)->execute();
        CampaignHeartbeat::deferUntil($campaign, $at);
        self::dispatch($this->app, $campaign)->delay($at);
    }

    private function pauseForContentChange(Campaign $campaign): void
    {
        $paused = Campaign::query()
            ->whereKey($campaign->getId())
            ->where('status', CampaignStatusEnum::SENDING->value)
            ->update(['status' => CampaignStatusEnum::PAUSED->value]);

        CampaignHeartbeat::stop($campaign);

        if ($paused === 1) {
            CampaignPausedForContentChange::dispatch($campaign->refresh());
        }
    }
}
