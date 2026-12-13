<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Actions;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignAudience;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignDraft;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Customers\Actions\Communication\SendEmailToPeopleAction;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Users\Models\Users;

/**
 * Renders the campaign for its first eligible recipient and mails that one email to a teammate.
 * Creates no campaign, no recipient rows and no history on the person, and opens are not tracked, so
 * the teammate's open never lands on the customer. The caller picks $to from a closed set (the acting
 * user, or a member of the company): never an address someone typed.
 */
class SendCampaignTestAction
{
    public function __construct(
        private readonly CampaignDraft $draft,
        private readonly Users $to,
    ) {
    }

    /**
     * @return array{person: People, audience: CampaignAudience}
     */
    public function execute(): array
    {
        if ($this->draft->channel !== 'email') {
            throw new ValidationException('A test send is for email campaigns.');
        }

        $audience = new ResolveCampaignAudienceAction($this->draft)->execute();
        $person = $audience->firstPerson();
        if ($person === null) {
            throw new ValidationException('Nobody in this audience can be emailed, so there is nothing to test. Nothing was sent.');
        }

        $row = $audience->eligible[0];
        new SendEmailToPeopleAction($person)->execute(
            to: $this->to->email,
            message: $this->draft->message,
            subject: $this->draft->subject,
            attachmentUrls: CampaignRecipient::mergeAttachmentUrls(
                $this->draft->attachmentUrls,
                $row['attachment_urls'] ?? [],
            ),
            templateName: $this->draft->templateName,
            important: $this->draft->important,
            fromAgent: $this->draft->agent,
            signatureOwner: $this->draft->user,
            variables: $row['variables'] ?? [],
            trackOpens: false,
        );

        return ['person' => $person, 'audience' => $audience];
    }
}
