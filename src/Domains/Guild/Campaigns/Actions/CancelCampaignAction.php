<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;

/**
 * A delayed job can't be pulled off the queue, so cancelling is a status the job reads when it wakes
 * (ProcessLeadCampaignJob exits on it). Only a campaign still waiting for its time can be cancelled:
 * once sending, part of it is already out.
 */
class CancelCampaignAction
{
    public function __construct(
        private readonly Campaign $campaign,
    ) {
    }

    public function execute(): Campaign
    {
        DB::connection('crm')->transaction(function (): void {
            /** @var Campaign $campaign */
            $campaign = Campaign::query()->whereKey($this->campaign->getId())->lockForUpdate()->firstOrFail();

            if (! AddRecipientsToCampaignAction::canAddTo($campaign)) {
                throw new ValidationException('Only a scheduled campaign that has not started sending can be cancelled.');
            }

            $campaign->recipients()
                ->where('status', CampaignRecipientStatusEnum::PENDING->value)
                ->update([
                    'status' => CampaignRecipientStatusEnum::SKIPPED->value,
                    'reason' => 'cancelled',
                ]);

            $campaign->syncCounts();
            $campaign->status = CampaignStatusEnum::CANCELLED->value;
            $campaign->saveOrFail();
        });

        return $this->campaign->refresh();
    }
}
