<?php

declare(strict_types=1);

namespace App\Console\Commands\Guild;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Kanvas\Guild\Campaigns\Actions\RequestCampaignApprovalAction;
use Kanvas\Guild\Campaigns\Approvals\CampaignApprovalPolicyService;
use Kanvas\Guild\Campaigns\Enums\CampaignApprovalReasonEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Campaigns\Jobs\ProcessCampaignJob;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Support\CampaignHeartbeat;
use Throwable;

class RedispatchStuckCampaignsCommand extends Command
{
    use KanvasJobsTrait;

    private const int QUIET_MINUTES = 10;
    private const int APPROVAL_QUIET_MINUTES = 15;

    protected $signature = 'kanvas:campaigns-redispatch-stuck';

    protected $description = 'Redispatch stuck campaigns and re-request approval for waiting ones with no request';

    public function handle(): int
    {
        $dispatched = 0;

        $sending = Campaign::query()
            ->where('is_deleted', 0)
            ->where(function (Builder $query): void {
                $quietSince = now()->subMinutes(self::QUIET_MINUTES);

                $query
                    ->where(function (Builder $sending) use ($quietSince): void {
                        $sending
                            ->where('status', CampaignStatusEnum::SENDING->value)
                            ->where('updated_at', '<', $quietSince);
                    })
                    ->orWhere(function (Builder $scheduled) use ($quietSince): void {
                        $scheduled
                            ->where('status', CampaignStatusEnum::SCHEDULED->value)
                            ->where('scheduled_at', '<=', $quietSince);
                    });
            });

        foreach ($sending->lazyById() as $campaign) {
            if (CampaignHeartbeat::isRunning($campaign) || $this->waitsOnLeases($campaign)) {
                continue;
            }

            $this->overwriteAppService($campaign->app);

            CampaignHeartbeat::deferUntil($campaign, now()->addMinutes(self::QUIET_MINUTES));
            ProcessCampaignJob::dispatch($campaign->app, $campaign);
            $dispatched++;
        }

        $this->info('Campaigns dispatched again: ' . $dispatched);
        $this->info('Approvals requested again: ' . $this->requestMissingApprovals());

        return self::SUCCESS;
    }

    private function requestMissingApprovals(): int
    {
        $requested = 0;

        $waiting = Campaign::query()
            ->where('recipient_type', RecipientTypeEnum::USER->value)
            ->whereIn('status', [CampaignStatusEnum::PENDING_APPROVAL->value, CampaignStatusEnum::PAUSED->value])
            ->where('updated_at', '<', now()->subMinutes(self::APPROVAL_QUIET_MINUTES))
            ->where('is_deleted', 0);

        foreach ($waiting->lazyById() as $campaign) {
            if ($campaign->pendingApproval(CampaignApprovalPolicyService::APPROVAL_TYPE) !== null) {
                continue;
            }

            $this->overwriteAppService($campaign->app);

            try {
                new RequestCampaignApprovalAction($campaign, $this->approvalReason($campaign))->execute();
                $requested++;
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $requested;
    }

    private function approvalReason(Campaign $campaign): CampaignApprovalReasonEnum
    {
        return $campaign->status === CampaignStatusEnum::PAUSED->value
            ? CampaignApprovalReasonEnum::CONTENT_CHANGED
            : CampaignApprovalReasonEnum::AUDIENCE_BUILT;
    }

    private function waitsOnLeases(Campaign $campaign): bool
    {
        $rows = $campaign->recipients()->where('is_deleted', 0);

        return ! (clone $rows)->where('status', CampaignRecipientStatusEnum::PENDING->value)->exists()
            && (clone $rows)->where('status', CampaignRecipientStatusEnum::SENDING->value)->exists();
    }
}
