<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Baka\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Actions\LaunchCampaignAction;
use Kanvas\Guild\Campaigns\Actions\ResolveCampaignAudienceAction;
use Kanvas\Guild\Campaigns\Actions\SendCampaignTestAction;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignDraft;
use Kanvas\Guild\Campaigns\Exceptions\CampaignTemplateNotFoundException;
use Kanvas\Guild\Campaigns\Exceptions\CampaignTestNotSentException;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\GuardsAdminForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesCompanyUserForTool;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use NeuronAI\Tools\ArrayProperty;
use NeuronAI\Tools\ObjectProperty;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\ToolPropertyInterface;
use Override;
use Throwable;

#[AgentTool(name: 'Create People Campaign', category: 'crm')]
class CreatePeopleCampaignTool extends Tool
{
    use GuardsAdminForTool;
    use HasKanvasContext;
    use ReportsToolOutcome;
    use ResolvesCompanyUserForTool;

    protected string $name = 'create_people_campaign';

    protected ?string $description = 'Send or schedule an email campaign to a list of people where each person gets something of '
        . 'their own: their own attachment(s), their own template variables, or files paired to them by name '
        . '(certificates, personalised greetings, ids). If every recipient gets the identical email and the same '
        . 'attachments, use create_lead_campaign instead. Pass recipients as '
        . '{person_id, variables, attachment_urls}: variables is a JSON object string whose keys become top-level '
        . 'template values; the template also always sees `people` (name, firstname, lastname, email, phone, '
        . 'custom_fields) and `content` (the message). To pair uploaded files to people without listing them, pass '
        . 'attachment_filesystem_ids plus attachment_match_field: a file matches the person whose custom field equals '
        . 'the file name without its extension (PA40876.pdf -> participant_id PA40876); people with no matching file '
        . 'are excluded and reported. attachment_urls at the top level go to everyone. Eligibility is re-verified: '
        . 'opted-out / do-not-contact / undeliverable / duplicate people are excluded even if passed. ALWAYS run once '
        . 'with test_to set to the requesting user\'s email first: that renders the first recipient and mails it to '
        . 'that teammate only, creating no campaign; only after they approve call again without test_to. Use '
        . 'create_template / list_templates for template_name. Set important only when the user explicitly asks. '
        . 'Admin-only.';

    /**
     * @return array<int, ToolPropertyInterface>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ArrayProperty(
                name: 'recipients',
                description: 'One entry per person. At least one is required, max ' . ResolveCampaignAudienceAction::MAX_RECIPIENTS . '.',
                required: true,
                items: new ObjectProperty(
                    name: 'recipient',
                    description: 'A person and what is specific to their email.',
                    properties: [
                        new ToolProperty(
                            name: 'person_id',
                            type: PropertyType::INTEGER,
                            description: 'The person id (required).',
                            required: true,
                        ),
                        new ToolProperty(
                            name: 'variables',
                            type: PropertyType::STRING,
                            description: 'Optional JSON object of template values for this person, e.g. {"Saludo":"Hola","IDParticipante":"40876"}.',
                            required: false,
                        ),
                        new ToolProperty(
                            name: 'attachment_urls',
                            type: PropertyType::STRING,
                            description: 'Optional comma-separated file URLs for this person only.',
                            required: false,
                        ),
                    ],
                ),
            ),
            new ToolProperty(
                name: 'message',
                type: PropertyType::STRING,
                description: 'The message body, available to the template as `content`.',
                required: true,
            ),
            new ToolProperty(
                name: 'subject',
                type: PropertyType::STRING,
                description: 'Email subject line.',
                required: false,
            ),
            new ToolProperty(
                name: 'schedule_at',
                type: PropertyType::STRING,
                description: 'Optional future date-time (e.g. "2026-08-10 09:00") to schedule the send. Omit to send now.',
                required: false,
            ),
            new ToolProperty(
                name: 'template_name',
                type: PropertyType::STRING,
                description: 'Name of a templates row to render the email in (from create_template or list_templates). Omit to use the default look.',
                required: false,
            ),
            new ArrayProperty(
                name: 'attachment_urls',
                description: 'Optional file URLs attached for every recipient (e.g. from upload_file_to_message or get_file_link).',
                required: false,
                items: new ToolProperty(name: 'url', type: PropertyType::STRING, description: 'A file URL.'),
            ),
            new ArrayProperty(
                name: 'attachment_filesystem_ids',
                description: 'Optional ids of uploaded files to pair to people by file name; requires attachment_match_field.',
                required: false,
                items: new ToolProperty(name: 'filesystem_id', type: PropertyType::INTEGER, description: 'A filesystem id from an attached file.'),
            ),
            new ToolProperty(
                name: 'attachment_match_field',
                type: PropertyType::STRING,
                description: 'The person custom field whose value equals the file name without extension, e.g. participant_id.',
                required: false,
            ),
            new ToolProperty(
                name: 'test_to',
                type: PropertyType::STRING,
                description: 'Email of a user in this company. When set, only that user receives the first recipient\'s rendered email and no campaign is created.',
                required: false,
            ),
            new ToolProperty(
                name: 'important',
                type: PropertyType::BOOLEAN,
                description: 'Flag the email as important/high-priority in the recipient\'s mail client. Defaults to false; only set true when the user explicitly asks for it.',
                required: false,
            ),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $recipients
     * @param  list<string>|null  $attachment_urls
     * @param  list<int>|null  $attachment_filesystem_ids
     *
     * @return array<string, mixed>
     */
    public function __invoke(
        array $recipients,
        string $message,
        ?string $subject = null,
        ?string $schedule_at = null,
        ?string $template_name = null,
        ?array $attachment_urls = null,
        ?bool $important = null,
        ?array $attachment_filesystem_ids = null,
        ?string $attachment_match_field = null,
        ?string $test_to = null,
    ): array {
        if ($denied = $this->requireAdminOrError()) {
            return $this->denied($denied['message']);
        }

        try {
            $people = CampaignDraft::peopleFromInput(['people' => array_map(
                static fn (mixed $row): array => is_array($row) ? ['people_id' => $row['person_id'] ?? 0, ...$row] : [],
                $recipients,
            )]);
            if ($people === []) {
                return $this->invalidArgs('Provide at least one recipient with a valid person_id.');
            }

            $draft = new CampaignDraft(
                app: $this->app,
                company: $this->company,
                user: $this->user,
                message: trim($message),
                subject: Str::trimToNull($subject),
                templateName: Str::trimToNull($template_name),
                attachmentUrls: CampaignDraft::urls($attachment_urls ?? []),
                important: $important ?? false,
                scheduledAt: CampaignDraft::scheduledAt($schedule_at),
                agent: $this->contextAgent(),
                people: $people,
                fileIds: CampaignDraft::ids($attachment_filesystem_ids ?? []),
                matchField: Str::trimToNull($attachment_match_field),
            );

            $testTo = Str::trimToNull($test_to);
            if ($testTo !== null) {
                return $this->sendTest($draft, $testTo);
            }

            $launch = new LaunchCampaignAction($draft)->execute();
        } catch (CampaignTemplateNotFoundException $e) {
            return $this->notFound(
                ['template_name' => $template_name],
                $e->getMessage() . ' Call create_template to make it, or list_templates to see what already exists.',
            );
        } catch (ValidationException $e) {
            return $this->invalidArgs($e->getMessage());
        }

        $audience = $launch->audience;
        if ($launch->campaign === null) {
            return $this->noop(
                ['excluded' => $audience->excluded, 'unmatched_files' => $audience->unmatchedFiles],
                'None of the given people are eligible to contact by email; nothing was sent. Tell the user which ones and why (see excluded[].compliance_status).',
            );
        }

        $campaign = $launch->campaign;

        return $this->ok(
            [
                'campaign_id' => $campaign->getId(),
                'campaign_uuid' => $campaign->uuid,
                'campaign_status' => $campaign->status,
                'important' => $campaign->is_important,
                'scheduled_at' => $campaign->scheduled_at?->toIso8601String(),
                'total_recipients' => count($audience->eligible),
                'excluded' => $audience->excluded,
                'unmatched_files' => $audience->unmatchedFiles,
            ],
            $this->buildNote($campaign->scheduled_at !== null, $audience->excluded, $audience->unmatchedFiles),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function sendTest(CampaignDraft $draft, string $testTo): array
    {
        $member = $this->resolveCompanyUserByEmail($testTo);
        if ($member === null) {
            return $this->denied(
                "test_to must be the email of a user in this company; \"{$testTo}\" is not one. Nothing was sent.",
                guidance: 'Ask for a teammate\'s email, or omit test_to to send the campaign itself.',
            );
        }

        try {
            $test = new SendCampaignTestAction($draft, $member)->execute();
        } catch (CampaignTestNotSentException $e) {
            return $this->failed($e->getMessage(), guidance: 'Do not create the campaign until a test send succeeds.');
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            return $this->failed(
                'The test email could not be sent: ' . $e->getMessage(),
                guidance: 'Do not create the campaign until a test send succeeds.',
            );
        }

        $audience = $test['audience'];
        if ($test['person'] === null) {
            return $this->noop(
                ['excluded' => $audience->excluded, 'unmatched_files' => $audience->unmatchedFiles],
                'None of the given people can be emailed, so no test was sent and no campaign was created. '
                . 'Tell the user which ones and why (see excluded[].compliance_status).',
            );
        }

        return $this->ok(
            [
                'test_sent_to' => $member->email,
                'rendered_for_person_id' => $test['person']->getId(),
                'rendered_for_name' => $test['person']->getName(),
                'would_send_to' => count($audience->excluded) > 0 ? 'the eligible people only' : 'everyone given',
                'excluded' => $audience->excluded,
                'unmatched_files' => $audience->unmatchedFiles,
            ],
            'A single test email went to that teammate and NO campaign was created. Ask them to check it, then '
            . 'call again without test_to to send the real campaign.',
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $excluded
     * @param  list<string>  $unmatchedFiles
     */
    private function buildNote(bool $isScheduled, array $excluded, array $unmatchedFiles): string
    {
        $note = $isScheduled
            ? 'Campaign scheduled. It will send at the scheduled time to the queued recipients.'
            : 'Campaign queued and sending now to the eligible people.';

        if ($excluded !== []) {
            $note .= ' ' . count($excluded) . ' of the given people were excluded and will NOT receive this email; '
                . 'always tell the user which ones and why (see excluded[].compliance_status: missing_attachment means '
                . 'no uploaded file matched that person, no_contact_info means no email on file). Never state or imply '
                . 'that everyone requested got the email.';
        }

        if ($unmatchedFiles !== []) {
            $note .= ' ' . count($unmatchedFiles) . ' uploaded file(s) matched nobody (see unmatched_files); tell the user.';
        }

        return $note;
    }
}
