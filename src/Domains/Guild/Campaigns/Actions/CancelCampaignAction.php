<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Kanvas\Approvals\Actions\CancelApprovalAction;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Approvals\CampaignApprovalPolicyService;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Campaigns\Support\CampaignHeartbeat;

class CancelCampaignAction
{
    public const string CANCELLED_REASON = 'cancelled';

    private const array CANCELLABLE = [
        CampaignStatusEnum::BUILDING,
        CampaignStatusEnum::PENDING_APPROVAL,
        CampaignStatusEnum::SCHEDULED,
        CampaignStatusEnum::PAUSED,
        CampaignStatusEnum::SENDING,
    ];

    public function __construct(
        private readonly Campaign $campaign,
    ) {
    }

    public function execute(): Campaign
    {
        DB::connection('crm')->transaction(function (): void {
            $current = Campaign::query()->whereKey($this->campaign->getId())->lockForUpdate()->firstOrFail();

            $cancelled = Campaign::query()
                ->whereKey($current->getId())
                ->whereIn('status', array_column(self::CANCELLABLE, 'value'))
                ->update([
                    'status' => CampaignStatusEnum::CANCELLED->value,
                    'settings' => $current->settingsJson(['finished_at' => now()->toIso8601String()]),
                ]);

            if ($cancelled === 0) {
                throw new ValidationException('Only a campaign that has not finished can be cancelled.');
            }

            $this->skipUnsentRows();
        });

        $this->withdrawOpenApproval();
        CampaignHeartbeat::stop($this->campaign);
        new RecountCampaignTotalsAction($this->campaign)->execute();

        return $this->campaign->refresh();
    }

    private function withdrawOpenApproval(): void
    {
        if ($this->campaign->recipient_type !== RecipientTypeEnum::USER) {
            return;
        }

        $open = $this->campaign->pendingApproval(CampaignApprovalPolicyService::APPROVAL_TYPE);

        if ($open !== null) {
            new CancelApprovalAction($open, 'Campaign cancelled')->execute();
        }
    }

    private function skipUnsentRows(): void
    {
        CampaignRecipient::query()
            ->where('lead_campaigns_id', $this->campaign->getId())
            ->where(
                fn (Builder $query) => $query
                    ->where('status', CampaignRecipientStatusEnum::PENDING->value)
                    ->orWhere(
                        fn (Builder $claimed) => $claimed
                            ->where('status', CampaignRecipientStatusEnum::SENDING->value)
                            ->whereNull('attempted_at')
                    )
            )
            ->update([
                'status' => CampaignRecipientStatusEnum::SKIPPED->value,
                'reason' => self::CANCELLED_REASON,
            ]);
    }
}
