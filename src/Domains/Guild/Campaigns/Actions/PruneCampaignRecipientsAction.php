<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Actions;

use Illuminate\Support\Carbon;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;

class PruneCampaignRecipientsAction
{
    private const int CHUNK_SIZE = 1000;

    public function __construct(
        private readonly Campaign $campaign,
    ) {
    }

    public function pruneDeliveredRows(Carbon $createdBefore): int
    {
        $this->freezeTotals();

        return $this->deleteInChunks($createdBefore, [
            CampaignRecipientStatusEnum::SENT->value,
            CampaignRecipientStatusEnum::DELIVERED->value,
            CampaignRecipientStatusEnum::OPENED->value,
        ]);
    }

    public function pruneAllRows(Carbon $createdBefore): int
    {
        $this->freezeTotals();

        return $this->deleteInChunks($createdBefore);
    }

    private function freezeTotals(): void
    {
        if (isset($this->campaign->settings['sent_rows_pruned_at'])) {
            return;
        }

        new RecountCampaignTotalsAction($this->campaign)->execute();

        $frozen = [
            'totals_by_status' => $this->campaign->recipientCountsByStatus(),
            'sent_rows_pruned_at' => now()->toIso8601String(),
        ];

        Campaign::query()
            ->whereKey($this->campaign->getId())
            ->update(['settings' => $this->campaign->settingsJson($frozen)]);

        $this->campaign->settings = [...($this->campaign->settings ?? []), ...$frozen];
    }

    private function deleteInChunks(Carbon $createdBefore, ?array $statuses = null): int
    {
        $deleted = 0;

        do {
            $query = CampaignRecipient::query()
                ->where('lead_campaigns_id', $this->campaign->getId())
                ->where('created_at', '<=', $createdBefore);

            if ($statuses !== null) {
                $query->whereIn('status', $statuses);
            }

            $chunk = $query->orderBy('id')->limit(self::CHUNK_SIZE)->delete();
            $deleted += $chunk;
        } while ($chunk === self::CHUNK_SIZE);

        return $deleted;
    }
}
