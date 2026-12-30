<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Support;

use Baka\Support\Str;
use Kanvas\Communication\Channels\Email\EmailComposer;
use Kanvas\Communication\Messages\DataTransferObject\Content;
use Kanvas\Communication\Messages\DataTransferObject\EmailOptions;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignAudience;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignDraft;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignVariable;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Campaigns\Services\CampaignVariableService;
use Kanvas\Guild\Customers\Actions\Communication\SendEmailToPeopleAction;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Support\LeadEmailPlaceholders;
use Kanvas\Templates\Support\PlainData;
use Kanvas\Templates\Support\TemplateSandbox;

/**
 * What one recipient of a lead or people campaign gets, with the tags in the subject and message
 * filled in. The job, the test send and the preview all compose here, so they cannot differ.
 */
final readonly class CampaignComposer
{
    public function __construct(
        private CampaignDraft $draft,
    ) {
    }

    public static function assertTagsAreValid(CampaignDraft $draft): void
    {
        TemplateSandbox::validateMessage($draft->message);
        TemplateSandbox::validateMessage((string) $draft->subject);
    }

    /**
     * Some tags compile and still cannot be filled in (`people.firstname|date`), so a campaign is
     * rendered once for its first recipient before it exists.
     */
    public function assertFillsInForFirst(CampaignAudience $audience): void
    {
        $recipient = $audience->firstRecipient();
        $variables = $audience->eligible[0]['variables'] ?? [];

        $this->message($recipient, $variables);
        $this->subject($recipient, $variables);
    }

    /**
     * Tags that name nothing, usually a typo; they come out blank. A known field that is empty for this
     * person is not one, nor is a custom field somebody else in the company has.
     *
     * @return list<string>
     */
    public function unknownTagsForFirst(CampaignAudience $audience): array
    {
        $data = PlainData::from($this->contextForFirst($audience));
        $paths = TemplateSandbox::messageVariables($this->draft->message . "\n" . $this->draft->subject);
        $variables = new CampaignVariableService($this->draft->app, $this->draft->company);

        $isKnown = static fn (array $path): bool => self::exists($data, $path)
            || (count($path) === 3
                && array_slice($path, 0, 2) === ['people', 'custom_fields']
                && $variables->hasCustomField($path[2]));

        return array_map(CampaignVariable::nameOf(...), array_values(array_filter(
            $paths,
            static fn (array $path): bool => ! $isKnown($path)
        )));
    }

    /**
     * @param list<string> $path
     */
    private static function exists(mixed $data, array $path): bool
    {
        foreach ($path as $key) {
            if (! is_array($data) || ! array_key_exists($key, $data)) {
                return false;
            }
            $data = $data[$key];
        }

        return true;
    }

    /**
     * @param array<string, mixed> $variables  the recipient's own values
     */
    public function message(Lead|People $recipient, array $variables = []): string
    {
        $message = TemplateSandbox::renderMessage($this->draft->message, $this->context($recipient, $variables));
        if (trim($message) === '') {
            throw new ValidationException('The message is empty for this recipient.');
        }

        return $message;
    }

    /**
     * On one line: a value holding a line break must not reach a mail header.
     *
     * @param array<string, mixed> $variables
     */
    public function subject(Lead|People $recipient, array $variables = []): ?string
    {
        return Str::trimToNull(Str::squish(
            TemplateSandbox::renderMessage((string) $this->draft->subject, $this->context($recipient, $variables))
        ));
    }

    /**
     * @param array<string, mixed> $variables
     * @param list<string> $attachmentUrls  the recipient's own, sent after the campaign's
     */
    public function email(
        Lead|People $recipient,
        array $variables = [],
        array $attachmentUrls = [],
        ?CampaignRecipient $slot = null,
        bool $trackOpens = true
    ): Content {
        $draft = $this->draft;
        $lead = $recipient instanceof Lead ? $recipient : null;
        $message = $this->message($recipient, $variables);
        $blocks = $lead !== null ? LeadEmailPlaceholders::blocksFor($lead, $message) : [];
        // The send takes unfilled placeholders out of the text, never out of the HTML made here.
        $htmlSource = LeadEmailPlaceholders::remove($draft->message, array_keys($blocks));

        return new SendEmailToPeopleAction($lead !== null ? $lead->people : $recipient)->compose(
            message: $message,
            subject: Str::trimToNull(LeadEmailPlaceholders::remove((string) $this->subject($recipient, $variables), []))
                ?? 'Message from ' . $draft->company->name,
            attachments: CampaignRecipient::mergeAttachmentUrls($draft->attachmentUrls, $attachmentUrls),
            template: $draft->templateName ?? EmailComposer::DEFAULT_TEMPLATE,
            options: new EmailOptions(
                templateData: $variables,
                // An internal assistant writes for its owner, not as the company's agent.
                companySignature: $lead !== null && ! ($draft->agent?->conversesWithUser() ?? false),
                leadId: $lead?->getId(),
                campaignRecipientId: $slot?->getId(),
                trackOpens: $trackOpens,
                important: $draft->important,
                html: TemplateSandbox::renderMessageHtml($htmlSource, $this->context($recipient, $variables)),
                blocks: LeadEmailPlaceholders::contentOf($blocks)
            ),
            fromAgent: $draft->agent,
            signatureOwner: $draft->user
        );
    }

    /**
     * For a teammate's eyes, so opening it is never counted on the person.
     */
    public function emailForFirst(CampaignAudience $audience): Content
    {
        $row = $audience->eligible[0];

        return $this->email(
            recipient: $audience->firstRecipient(),
            variables: $row['variables'] ?? [],
            attachmentUrls: $row['attachment_urls'] ?? [],
            trackOpens: false
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function contextForFirst(CampaignAudience $audience): array
    {
        return $this->context($audience->firstRecipient(), $audience->eligible[0]['variables'] ?? []);
    }

    /**
     * The order the email template reads them in: the recipient's own values may restate the person,
     * never the company or the app. Loaded relations are left off the lead because the job and the
     * preview load different ones.
     *
     * @param array<string, mixed> $variables
     * @return array<string, mixed>
     */
    private function context(Lead|People $recipient, array $variables): array
    {
        $isLead = $recipient instanceof Lead;

        return [
            'people' => $isLead ? $recipient->people : $recipient,
            ...($isLead ? ['lead' => $recipient->withoutRelations()] : []),
            ...$variables,
            'app' => $this->draft->app,
            'company' => $this->draft->company,
        ];
    }
}
