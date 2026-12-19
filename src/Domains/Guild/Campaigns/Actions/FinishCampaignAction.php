<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Actions;

use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;

class FinishCampaignAction
{
    public function __construct(
        private readonly Campaign $campaign,
    ) {
    }

    public function execute(): bool
    {
        return $this->campaign->getConnection()->transaction(function (): bool {
            /** @var Campaign $locked */
            $locked = Campaign::query()->whereKey($this->campaign->getId())->lockForUpdate()->firstOrFail();
            if ($locked->status !== CampaignStatusEnum::SENDING->value || $this->hasRowsInFlight()) {
                return false;
            }

            $totals = new RecountCampaignTotalsAction($locked)->execute();
            $status = ($totals['sent_count'] === 0 && $totals['failed_count'] > 0)
                ? CampaignStatusEnum::FAILED
                : CampaignStatusEnum::SENT;

            return Campaign::query()
                ->whereKey($locked->getId())
                ->where('status', CampaignStatusEnum::SENDING->value)
                ->update([
                    'status' => $status->value,
                    'settings' => $locked->settingsJson(['finished_at' => now()->toIso8601String()]),
                ]) === 1;
        });
    }

    private function hasRowsInFlight(): bool
    {
        return CampaignRecipient::query()
            ->where('lead_campaigns_id', $this->campaign->getId())
            ->notDeleted()
            ->whereIn('status', [
                CampaignRecipientStatusEnum::PENDING->value,
                CampaignRecipientStatusEnum::SENDING->value,
            ])
            ->exists();
    }
}
