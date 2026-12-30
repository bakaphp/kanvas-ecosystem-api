<?php

declare(strict_types=1);

namespace Tests\Traits;

use Kanvas\Approvals\Enums\ApprovalStatusEnum;
use Kanvas\Approvals\Models\ApprovalRequest;
use Kanvas\Guild\Campaigns\Approvals\CampaignApprovalPolicyService;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Ramsey\Uuid\Uuid;

trait RecordsCampaignApprovals
{
    private function recordApprovalIfStarted(Campaign $campaign): void
    {
        $started = [
            CampaignStatusEnum::SENDING->value,
            CampaignStatusEnum::SENT->value,
            CampaignStatusEnum::FAILED->value,
        ];

        if (in_array($campaign->status, $started, true)) {
            $this->recordCampaignApproval($campaign);
        }
    }

    private function recordCampaignApproval(Campaign $campaign): void
    {
        ApprovalRequest::query()->insert([
            'uuid' => Uuid::uuid4()->toString(),
            'apps_id' => $campaign->apps_id,
            'companies_id' => $campaign->companies_id,
            'system_modules_id' => $campaign->approvalSystemModuleId(),
            'entity_id' => $campaign->getId(),
            'approval_type' => CampaignApprovalPolicyService::APPROVAL_TYPE,
            'status' => ApprovalStatusEnum::APPROVED->value,
            'current_step' => 0,
            'resolved_at' => now(),
            'is_deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
