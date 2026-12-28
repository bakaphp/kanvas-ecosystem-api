<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Approvals;

use Baka\Users\Contracts\UserInterface;
use Kanvas\Approvals\Contracts\ApprovalHandlerInterface;
use Kanvas\Approvals\Contracts\ApprovalRejectionHandlerInterface;
use Kanvas\Approvals\Contracts\ApprovalWithdrawalHandlerInterface;
use Kanvas\Approvals\Models\ApprovalRequest;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Actions\ApproveCampaignAction;
use Kanvas\Guild\Campaigns\Actions\CancelCampaignAction;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Override;

final class CampaignApprovalHandler implements
    ApprovalHandlerInterface,
    ApprovalRejectionHandlerInterface,
    ApprovalWithdrawalHandlerInterface
{
    #[Override]
    public function handle(ApprovalRequest $request, ?UserInterface $approver): array
    {
        return new ApproveCampaignAction($this->campaign($request), $request)->execute();
    }

    #[Override]
    public function reject(ApprovalRequest $request, ?UserInterface $approver, ?string $reason): array
    {
        return $this->cancel($request);
    }

    #[Override]
    public function withdrawn(ApprovalRequest $request, ?string $reason): array
    {
        return $this->cancel($request);
    }

    private function cancel(ApprovalRequest $request): array
    {
        $campaign = $this->campaign($request);

        // An edit closes the old request to ask again; the campaign itself goes on.
        if (! $campaign->isAwaiting($request)) {
            return ['cancelled' => false, 'status' => $campaign->status];
        }

        if ($campaign->status === CampaignStatusEnum::CANCELLED->value) {
            return ['cancelled' => false, 'status' => $campaign->status];
        }

        try {
            new CancelCampaignAction($campaign)->execute();
        } catch (ValidationException $exception) {
            return ['cancelled' => false, 'message' => $exception->getMessage()];
        }

        return ['cancelled' => true];
    }

    private function campaign(ApprovalRequest $request): Campaign
    {
        $campaign = $request->resolveEntity();

        return $campaign instanceof Campaign
            ? $campaign
            : throw new ValidationException('The campaign under approval no longer exists.');
    }
}
