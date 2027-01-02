<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\DataTransferObject\AudienceCriteria;
use Kanvas\Guild\Campaigns\DataTransferObject\UserCampaign as UserCampaignData;
use Kanvas\Guild\Campaigns\Enums\CampaignApprovalReasonEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Campaigns\Jobs\BuildCampaignAudienceJob;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Campaigns\Support\CampaignContent;

/**
 * Edits a campaign that waits for approval. The open request is for a version nobody will send any more, so it
 * is closed and a new one opened. Clearing `approval_request_id` under the row lock comes first: from there an
 * approval of the old request, even one already in flight, starts nothing.
 */
class UpdateUserCampaignAction
{
    private const array EDITABLE = [
        CampaignStatusEnum::PENDING_APPROVAL->value,
        CampaignStatusEnum::PAUSED->value,
    ];
    private const array UNSENT = [
        CampaignRecipientStatusEnum::PENDING->value,
        CampaignRecipientStatusEnum::SKIPPED->value,
    ];

    /**
     * @param array<string, mixed> $changes  what UserCampaign::forUpdate() takes; a key left out stays as it is
     */
    public function __construct(
        private readonly Campaign $campaign,
        private readonly array $changes,
    ) {
    }

    public function execute(): Campaign
    {
        $rebuildsAudience = DB::connection('crm')->transaction(fn (): bool => $this->apply());

        $this->campaign->refresh()->withdrawReplacedApprovals();

        if ($rebuildsAudience) {
            BuildCampaignAudienceJob::start($this->campaign, $this->campaign->criteria);
        } else {
            new RequestCampaignApprovalAction($this->campaign, CampaignApprovalReasonEnum::EDITED)->execute();
        }

        return $this->campaign->refresh();
    }

    private function apply(): bool
    {
        $campaign = Campaign::query()->whereKey($this->campaign->getId())->lockForUpdate()->firstOrFail();

        if ($campaign->recipient_type !== RecipientTypeEnum::USER
            || ! in_array($campaign->status, self::EDITABLE, true)) {
            throw new ValidationException(
                'Only a campaign to the app users that is waiting for approval can be edited. This one is '
                . $campaign->status . '.'
            );
        }

        // Built from the locked row: two people editing at once would otherwise put back each other's old values.
        $data = UserCampaignData::forUpdate($campaign, $this->changes);
        $draft = $data->toCampaign();
        $content = CampaignContent::load($draft);
        $content->assertHasUnsubscribeFooter();

        $rebuildsAudience = ! $data->criteria->equals(AudienceCriteria::from($campaign->criteria ?? []));

        if ($rebuildsAudience) {
            $this->clearAudience($campaign);
        }

        $keptSettings = array_diff_key(
            $campaign->settings ?? [],
            array_flip(UserCampaignData::BUTTON_SETTINGS)
        );

        $campaign->forceFill([
            'subject' => $draft->subject,
            'template_name' => $draft->template_name,
            'criteria' => $draft->criteria,
            'scheduled_at' => $draft->scheduled_at,
            'settings' => [...$keptSettings, ...$draft->settings],
            'content_hash' => $content->hash(),
            'approval_request_id' => null,
            'status' => $rebuildsAudience
                ? CampaignStatusEnum::BUILDING->value
                : CampaignStatusEnum::PENDING_APPROVAL->value,
        ])->saveOrFail();

        return $rebuildsAudience;
    }

    private function clearAudience(Campaign $campaign): void
    {
        $rows = CampaignRecipient::query()->where('lead_campaigns_id', $campaign->getId());

        if ((clone $rows)->whereNotIn('status', self::UNSENT)->exists()) {
            throw new ValidationException(
                'This campaign already went out to some people, so who gets it can no longer change.'
            );
        }

        // Rows leave for good: the build writes one per user again, and a leftover would hold its unique key.
        $rows->toBase()->delete();
        $campaign->total_recipients = 0;
        $campaign->skipped_count = 0;
    }
}
