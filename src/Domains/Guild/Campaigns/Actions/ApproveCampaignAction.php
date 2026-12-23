<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Actions;

use Kanvas\Approvals\Models\ApprovalRequest;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Events\CampaignPausedForContentChange;
use Kanvas\Guild\Campaigns\Jobs\ProcessCampaignJob;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Support\CampaignContent;

class ApproveCampaignAction
{
    private const array AWAITING_APPROVAL = [
        CampaignStatusEnum::PENDING_APPROVAL,
        CampaignStatusEnum::PAUSED,
    ];

    public function __construct(
        private readonly Campaign $campaign,
        private readonly ApprovalRequest $request,
    ) {
    }

    public function execute(): array
    {
        $campaign = $this->campaign->refresh();
        $awaiting = CampaignStatusEnum::from($campaign->status);

        if (! in_array($awaiting, self::AWAITING_APPROVAL, true)) {
            return ['dispatched' => false, 'status' => $campaign->status];
        }

        $currentHash = CampaignContent::load($campaign)->hash();
        $frozenHash = $this->request->payload['content_hash'] ?? $currentHash;

        if (! hash_equals($frozenHash, $currentHash)) {
            return $this->holdForContentChange($campaign, $awaiting);
        }

        $isScheduled = $campaign->scheduled_at?->isFuture() ?? false;
        $next = $isScheduled ? CampaignStatusEnum::SCHEDULED : CampaignStatusEnum::SENDING;

        $claimed = Campaign::query()
            ->whereKey($campaign->getId())
            ->where('status', $awaiting->value)
            ->where('approval_request_id', $this->request->getId())
            ->update([
                'status' => $next->value,
                'content_hash' => $frozenHash,
            ]);

        if ($claimed === 0) {
            return ['dispatched' => false, 'status' => $campaign->refresh()->status];
        }

        $job = ProcessCampaignJob::dispatch($campaign->app, $campaign->refresh());

        if ($isScheduled) {
            $job->delay($campaign->scheduled_at);
        }

        return [
            'dispatched' => true,
            'status' => $next->value,
            'scheduled_at' => $campaign->scheduled_at?->toIso8601String(),
        ];
    }

    private function holdForContentChange(Campaign $campaign, CampaignStatusEnum $awaiting): array
    {
        $paused = Campaign::query()
            ->whereKey($campaign->getId())
            ->where('status', $awaiting->value)
            ->where('approval_request_id', $this->request->getId())
            ->update(['status' => CampaignStatusEnum::PAUSED->value]);

        if ($paused === 1) {
            CampaignPausedForContentChange::dispatch($campaign->refresh());
        }

        return ['dispatched' => false, 'status' => CampaignStatusEnum::PAUSED->value, 'content_changed' => true];
    }
}
