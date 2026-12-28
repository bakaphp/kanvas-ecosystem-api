<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\Approvals\Models\ApprovalRequest;
use Kanvas\Guild\Campaigns\Approvals\CampaignApprovalPolicyService;
use Kanvas\Guild\Campaigns\Enums\CampaignApprovalReasonEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Support\CampaignContent;
use Kanvas\Guild\Campaigns\Support\UserCampaignReport;

class RequestCampaignApprovalAction
{
    public function __construct(
        private readonly Campaign $campaign,
        private readonly CampaignApprovalReasonEnum $reason,
    ) {
    }

    public function execute(): ?ApprovalRequest
    {
        return DB::connection('crm')->transaction(function (): ?ApprovalRequest {
            $campaign = Campaign::query()
                ->whereKey($this->campaign->getId())
                ->lockForUpdate()
                ->firstOrFail();

            if ($campaign->status !== $this->reason->awaitedStatus()->value) {
                return null;
            }

            $open = $campaign->openApprovalRequest();

            if ($open !== null) {
                $this->clearApprovalError($campaign);

                return $open;
            }

            // Left open when an edit stopped halfway: approving it would send nothing, and it blocks a new one.
            $campaign->withdrawReplacedApprovals();

            if (! CampaignApprovalPolicyService::existsFor($campaign)) {
                $this->recordApprovalError($campaign, 'no_policy');
                new CancelCampaignAction($campaign)->execute();

                return null;
            }

            $content = CampaignContent::load($campaign);

            if (! $content->hasUnsubscribeFooter()) {
                $this->recordApprovalError($campaign, 'missing_unsubscribe_footer');

                return null;
            }

            $request = $campaign->requestApproval(
                CampaignApprovalPolicyService::APPROVAL_TYPE,
                payload: $this->payload($campaign, $content),
                requestedBy: $campaign->user,
            );

            if ($request !== null) {
                Campaign::query()
                    ->whereKey($campaign->getId())
                    ->update(['approval_request_id' => $request->getId()]);
                $this->clearApprovalError($campaign);
            }

            return $request;
        });
    }

    private function recordApprovalError(Campaign $campaign, string $error): void
    {
        $campaign->settings = [...($campaign->settings ?? []), 'approval_error' => $error];
        $campaign->saveOrFail();
    }

    private function clearApprovalError(Campaign $campaign): void
    {
        $settings = $campaign->settings ?? [];

        if (! array_key_exists('approval_error', $settings)) {
            return;
        }

        unset($settings['approval_error']);
        $campaign->settings = $settings;
        $campaign->saveOrFail();
    }

    private function payload(Campaign $campaign, CampaignContent $content): array
    {
        return [
            'content_hash' => $content->hash(),
            'reason' => $this->reason->value,
            'recipient_count' => $campaign->total_recipients,
            'skipped_count' => $campaign->skipped_count,
            'skipped_by_reason' => new UserCampaignReport($campaign)->reasonsFor(CampaignRecipientStatusEnum::SKIPPED),
            'template_name' => $campaign->template_name,
            'subject' => $campaign->subject,
            'scheduled_at' => $campaign->scheduled_at?->toIso8601String(),
        ];
    }
}
