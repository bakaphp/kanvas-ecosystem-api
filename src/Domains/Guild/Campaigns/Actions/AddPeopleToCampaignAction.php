<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Actions;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignAudience;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignDraft;
use Kanvas\Guild\Campaigns\Models\Campaign;

class AddPeopleToCampaignAction
{
    /**
     * @param array<int, array{attachment_urls: list<string>, variables: array<string, mixed>}> $people  keyed by people id
     */
    public function __construct(
        private readonly Campaign $campaign,
        private readonly array $people,
    ) {
    }

    /**
     * @return array{added: int, already_in_campaign: list<int>, audience: CampaignAudience}
     */
    public function execute(): array
    {
        if ($this->campaign->channel !== 'email') {
            throw new ValidationException('People can be added to email campaigns only.');
        }
        if (! AddRecipientsToCampaignAction::canAddTo($this->campaign)) {
            throw new ValidationException(AddRecipientsToCampaignAction::NOT_SCHEDULED);
        }

        $audience = new ResolveCampaignAudienceAction(
            CampaignDraft::forAddingTo($this->campaign, $this->people),
        )->execute();
        if ($audience->isEmpty()) {
            return ['added' => 0, 'already_in_campaign' => [], 'audience' => $audience];
        }

        return [
            ...new AddRecipientsToCampaignAction($this->campaign)->execute($audience->eligible),
            'audience' => $audience,
        ];
    }
}
