<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;

/**
 * The first-open claim is a conditional UPDATE (`opened_at IS NULL`) rather than read-then-write, so
 * two opens delivered concurrently can't both count as first.
 */
class RecordCampaignRecipientOpenAction
{
    public function __construct(
        private readonly CampaignRecipient $recipient,
    ) {
    }

    /**
     * @return bool whether this was the recipient's first open
     */
    public function execute(): bool
    {
        return DB::connection('crm')->transaction(function (): bool {
            $firstOpen = CampaignRecipient::query()
                ->whereKey($this->recipient->getId())
                ->whereNull('opened_at')
                ->update([
                    'opened_at' => Carbon::now(),
                    'open_count' => DB::raw('open_count + 1'),
                ]) === 1;

            if ($firstOpen) {
                $this->recipient->advanceTo(CampaignRecipientStatusEnum::OPENED);
                Campaign::query()->whereKey($this->recipient->lead_campaigns_id)->increment('opened_count');
            } else {
                CampaignRecipient::query()->whereKey($this->recipient->getId())->increment('open_count');
            }

            $this->recipient->refresh();

            return $firstOpen;
        });
    }
}
