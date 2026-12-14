<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Actions;

use Illuminate\Support\Facades\DB;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;

/**
 * Appends more people-only recipients to a campaign that hasn't started sending yet. Only safe
 * while the campaign is still SCHEDULED with a future scheduled_at — once ProcessCampaignJob
 * is dispatched (sending/sent/failed) it has already read its one-shot recipient list, so a late
 * insert would sit PENDING forever. The caller creates a new campaign for those people instead.
 */
class AddRecipientsToCampaignAction
{
    public const string NOT_SCHEDULED = 'This campaign is no longer scheduled (it is already sending, sent, failed or '
        . 'cancelled), so recipients can no longer be added to it. Create a new campaign for these people instead.';

    public function __construct(
        private readonly Campaign $campaign,
    ) {
    }

    public static function canAddTo(Campaign $campaign): bool
    {
        return $campaign->recipient_type !== RecipientTypeEnum::USER
            && $campaign->approval_request_id === null
            && $campaign->status === CampaignStatusEnum::SCHEDULED->value
            && $campaign->scheduled_at !== null
            && $campaign->scheduled_at->isFuture();
    }

    /**
     * @param  array<int, array<string, mixed>>  $eligibleRecipients  Resolver eligible rows (people_id).
     *
     * @return array{added: int, already_in_campaign: list<int>}
     */
    public function execute(array $eligibleRecipients): array
    {
        $added = 0;
        $alreadyInCampaign = [];

        // Under the campaign's row lock, which cancel and the job's start take too: a check made before
        // it could pass while a cancel or the start commits, leaving pending rows nobody sends.
        DB::connection('crm')->transaction(function () use ($eligibleRecipients, &$added, &$alreadyInCampaign): void {
            /** @var Campaign $campaign */
            $campaign = Campaign::query()->whereKey($this->campaign->getId())->lockForUpdate()->firstOrFail();
            if (! self::canAddTo($campaign)) {
                throw new ValidationException(self::NOT_SCHEDULED);
            }

            $existingPeopleIds = $campaign->recipients()
                ->whereNotNull('peoples_id')
                ->pluck('peoples_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            $newRows = [];
            foreach ($eligibleRecipients as $row) {
                $peopleId = (int) ($row['people_id'] ?? 0);

                if ($peopleId === 0) {
                    continue;
                }

                if (in_array($peopleId, $existingPeopleIds, true)) {
                    $alreadyInCampaign[] = $peopleId;

                    continue;
                }

                $existingPeopleIds[] = $peopleId;
                $newRows[$peopleId] = $row;
            }

            if ($newRows === []) {
                return;
            }

            if ($campaign->total_recipients + count($newRows) > ResolveCampaignAudienceAction::MAX_RECIPIENTS) {
                throw new ValidationException(
                    'This campaign would go over ' . ResolveCampaignAudienceAction::MAX_RECIPIENTS
                    . ' recipients. Create a new campaign for these people instead.'
                );
            }

            foreach ($newRows as $peopleId => $row) {
                CampaignRecipient::pending(
                    campaign: $campaign,
                    leadId: null,
                    peopleId: $peopleId,
                    attachmentUrls: $row['attachment_urls'] ?? [],
                    variables: $row['variables'] ?? [],
                )->saveOrFail();
            }

            $added = count($newRows);
            $campaign->total_recipients += $added;
            $campaign->saveOrFail();
        });
        $this->campaign->refresh();

        return [
            'added' => $added,
            'already_in_campaign' => $alreadyInCampaign,
        ];
    }
}
