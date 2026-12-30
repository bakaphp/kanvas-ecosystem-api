<?php

declare(strict_types=1);

namespace App\Console\Commands\Guild;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Kanvas\Guild\Campaigns\Actions\PruneCampaignRecipientsAction;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Campaigns\Enums\UserCampaignSettingEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Support\UserCampaignSettings;

class PruneCampaignRecipientsCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:campaigns-prune-recipients';

    protected $description = 'Delete the working rows of finished user campaigns after their retention window';

    public function handle(): int
    {
        $deleted = 0;

        $finished = Campaign::query()
            ->where('recipient_type', RecipientTypeEnum::USER->value)
            ->whereIn('status', [
                CampaignStatusEnum::SENT->value,
                CampaignStatusEnum::FAILED->value,
                CampaignStatusEnum::CANCELLED->value,
            ])
            ->where('is_deleted', 0);

        foreach ($finished->lazyById() as $campaign) {
            $finishedAt = $this->finishedAt($campaign);

            if ($finishedAt === null) {
                continue;
            }

            $this->overwriteAppService($campaign->app);

            $deleted += $this->pruneCampaign($campaign, $finishedAt);
        }

        $this->info('Campaign recipient rows deleted: ' . $deleted);

        return self::SUCCESS;
    }

    private function pruneCampaign(Campaign $campaign, Carbon $finishedAt): int
    {
        $prune = new PruneCampaignRecipientsAction($campaign);
        $retentionDays = new UserCampaignSettings($campaign->app)->retentionDays();
        $problemRowsCutoff = now()->subDays(max($retentionDays, UserCampaignSettingEnum::PROBLEM_ROWS_RETENTION_DAYS));
        $deliveredRowsCutoff = now()->subDays($retentionDays);

        if ($finishedAt->lte($problemRowsCutoff)) {
            return $prune->pruneAllRows($problemRowsCutoff);
        }

        if ($finishedAt->lte($deliveredRowsCutoff)) {
            return $prune->pruneDeliveredRows($deliveredRowsCutoff);
        }

        return 0;
    }

    private function finishedAt(Campaign $campaign): ?Carbon
    {
        $finishedAt = $campaign->settings['finished_at'] ?? null;

        return is_string($finishedAt) ? Carbon::parse($finishedAt) : null;
    }
}
