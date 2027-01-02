<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Actions;

use Kanvas\Communication\Channels\Email\EmailComposer;
use Kanvas\Communication\Channels\Email\EmailNotComposedException;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Communication\Messages\Models\Request;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignAudience;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignDraft;
use Kanvas\Guild\Campaigns\Support\CampaignComposer;
use Kanvas\Guild\Customers\Models\People;

/**
 * The email the first eligible recipient would get, for the author to look at. The delivery it is
 * rendered from is never saved, so nothing is sent and nothing reaches the ledger.
 */
class PreviewCampaignEmailAction
{
    public function __construct(
        private readonly CampaignDraft $draft,
    ) {
    }

    /**
     * @return array{subject: string, html: string, rendered_for: People, unknown_tags: list<string>}
     */
    public function execute(): array
    {
        if ($this->draft->channel !== 'email') {
            throw new ValidationException('A preview is for email campaigns.');
        }

        CampaignComposer::assertTagsAreValid($this->draft);

        $audience = new ResolveCampaignAudienceAction($this->draft)->first();
        $person = $audience?->firstPerson();
        if ($person === null) {
            throw new ValidationException(CampaignAudience::NOBODY_TO_EMAIL);
        }

        $composer = new CampaignComposer($this->draft);
        $email = new EmailComposer($this->delivery($person), $composer->emailForFirst($audience));

        try {
            return [
                'subject' => $email->subject(),
                'html' => $email->html(),
                'rendered_for' => $person,
                'unknown_tags' => $composer->unknownTagsForFirst($audience),
            ];
        } catch (EmailNotComposedException $e) {
            throw new ValidationException('The email could not be rendered: ' . $e->getMessage());
        }
    }

    private function delivery(People $person): Delivery
    {
        return new Delivery()
            ->setRelation('app', $this->draft->app)
            ->setRelation('company', $this->draft->company)
            ->setRelation('request', new Request()->setRelation('people', $person));
    }
}
