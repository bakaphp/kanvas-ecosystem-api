<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Actions;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignAudience;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignDraft;
use Kanvas\Guild\Campaigns\Exceptions\CampaignTestNotSentException;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Customers\Actions\Communication\SendEmailToPeopleAction;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Templates\Support\PlainData;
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
     * @return array{person: People|null, audience: CampaignAudience}  no person: nobody could be emailed, nothing sent
     */
    public function execute(): array
    {
        if ($this->draft->channel !== 'email') {
            throw new ValidationException('A test send is for email campaigns.');
        }

        $audience = new ResolveCampaignAudienceAction($this->draft)->execute();
        $person = $audience->firstPerson();
        if ($person === null) {
            return ['person' => null, 'audience' => $audience];
        }

        $row = $audience->eligible[0];
        // A lead campaign's template can read the lead; the real send renders with it, so the test does too.
        $lead = $this->draft->isForLeads() ? $audience->candidates->get((int) $row['lead_id']) : null;

        try {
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
                variables: [
                    ...($row['variables'] ?? []),
                    ...($lead !== null ? ['lead' => PlainData::from($lead)] : []),
                ],
                trackOpens: false,
            );
        } catch (ValidationException $e) {
            throw new CampaignTestNotSentException('The test email could not be sent: ' . $e->getMessage());
        }

        return ['person' => $person, 'audience' => $audience];
    }
}
