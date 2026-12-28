<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Baka\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Actions\LaunchCampaignAction;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignDraft;
use Kanvas\Guild\Campaigns\Exceptions\CampaignTemplateNotFoundException;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\GuardsAdminForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use NeuronAI\Tools\ArrayProperty;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\ToolPropertyInterface;
use Override;

/**
 * Sends (or schedules) an email campaign to a set of standalone people (no lead attached) — the
 * CONFIRMED send step after import_people_list. It never trusts the given people_ids blindly: every
 * one is re-checked server-side (opted-out / do-not-contact / undeliverable / duplicate are dropped
 * no matter what is passed). Email only in v1. Admin-only.
 *
 * The email body always rides inside a `templates` row (default `first-time-agent-engagement`) — use
 * create_template to design a different one first, list_templates / get_template to find or inspect
 * an existing one, then pass its name here as template_name.
 */
#[AgentTool(name: 'Create Lead Campaign', category: 'crm')]
class CreateLeadCampaignTool extends Tool
{
    use GuardsAdminForTool;
    use HasKanvasContext;
    use ReportsToolOutcome;

    protected string $name = 'create_lead_campaign';

    protected ?string $description = 'CRM records only; people who registered in the app are not reached by this. '
        . 'Send or schedule ONE identical email to specific people by id — typically the '
        . 'people_ids returned by import_people_list. Everyone gets the same body and the same attachments; when each '
        . 'person needs their own attachment or their own template values (a certificate, a personal greeting), use '
        . 'create_people_campaign instead. The tool re-verifies eligibility, so opted-out / '
        . 'do-not-contact / undeliverable / duplicate people are excluded even if passed. Email only in v1. '
        . 'Provide schedule_at (a future date-time) to schedule instead of sending now. To use a different look '
        . 'than the default, first create_template (or list_templates to reuse one you already have) and pass '
        . 'its name as template_name. Set important to true ONLY when the user explicitly asks for the email to '
        . 'be flagged important/urgent in the recipient\'s mail client — it defaults to false, and routine '
        . 'outreach must never be marked important. Admin-only.';

    /**
     * @return array<int, ToolPropertyInterface>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ArrayProperty(
                name: 'people_ids',
                description: 'People ids to message, from import_people_list. At least one is required.',
                required: true,
                items: new ToolProperty(name: 'person_id', type: PropertyType::INTEGER, description: 'A person id.'),
            ),
            new ToolProperty(
                name: 'message',
                type: PropertyType::STRING,
                description: 'The message body. Tags such as {{ people.firstname }} are filled in for each recipient.',
                required: true,
            ),
            new ToolProperty(name: 'subject', type: PropertyType::STRING, description: 'Email subject line.', required: false),
            new ToolProperty(name: 'schedule_at', type: PropertyType::STRING, description: 'Optional future date-time (e.g. "2026-08-10 09:00") to schedule the send. Omit to send now.', required: false),
            new ToolProperty(
                name: 'template_name',
                type: PropertyType::STRING,
                description: 'Name of a templates row to render the email in (from create_template or list_templates). '
                    . 'Omit to use the default look.',
                required: false,
            ),
            new ArrayProperty(
                name: 'attachment_urls',
                description: 'Optional file URLs to attach to the email, shared by every recipient (e.g. from upload_file_to_message).',
                required: false,
                items: new ToolProperty(name: 'url', type: PropertyType::STRING, description: 'A file URL.'),
            ),
            new ToolProperty(
                name: 'important',
                type: PropertyType::BOOLEAN,
                description: 'Flag the email as important/high-priority in the recipient\'s mail client. Defaults to '
                    . 'false — only set true when the user explicitly asks for it.',
                required: false,
            ),
        ];
    }

    /**
     * @param  list<int>  $people_ids
     * @param  list<string>|null  $attachment_urls
     *
     * @return array<string, mixed>
     */
    public function __invoke(
        array $people_ids,
        string $message,
        ?string $subject = null,
        ?string $schedule_at = null,
        ?string $template_name = null,
        ?array $attachment_urls = null,
        ?bool $important = null,
    ): array {
        if ($denied = $this->requireAdminOrError()) {
            return $this->denied($denied['message'], ['status' => 'error', 'message' => $denied['message']]);
        }

        $people = CampaignDraft::peopleFromInput(['people_ids' => $people_ids]);
        if ($people === []) {
            $message = 'Provide at least one valid person id.';

            return $this->invalidArgs($message, ['status' => 'error', 'message' => $message]);
        }

        try {
            $launch = new LaunchCampaignAction(new CampaignDraft(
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
            ))->execute();
        } catch (CampaignTemplateNotFoundException $e) {
            $message = $e->getMessage() . ' Call create_template to make it, or list_templates to see what already exists.';

            return $this->notFound(
                ['status' => 'error', 'message' => $message, 'template_name' => $template_name],
                $message,
            );
        } catch (ValidationException $e) {
            return $this->invalidArgs($e->getMessage(), ['status' => 'error', 'message' => $e->getMessage()]);
        }

        $campaign = $launch->campaign;
        if ($campaign === null) {
            return $this->noop(
                [
                    'status' => 'error',
                    'message' => 'None of the given people are eligible to contact by email — nothing was sent.',
                    'excluded' => $launch->audience->excluded,
                ],
                'No campaign was created. Tell the user which people and why (see excluded[].compliance_status).',
            );
        }

        return $this->ok(
            [
                'status' => 'success',
                'campaign_id' => $campaign->getId(),
                'campaign_uuid' => $campaign->uuid,
                'campaign_status' => $campaign->status,
                'important' => $campaign->is_important,
                'scheduled_at' => $campaign->scheduled_at?->toIso8601String(),
                'total_recipients' => count($launch->audience->eligible),
                'excluded' => $launch->audience->excluded,
            ],
            $this->buildNote($campaign->scheduled_at !== null, $launch->audience->excluded),
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $excluded
     */
    private function buildNote(bool $isScheduled, array $excluded): string
    {
        $note = $isScheduled
            ? 'Campaign scheduled. It will send at the scheduled time to the queued recipients.'
            : 'Campaign queued and sending now to the eligible people.';

        if ($excluded === []) {
            return $note;
        }

        return $note . ' ' . count($excluded) . ' of the given people were excluded and will NOT receive this '
            . 'email — always tell the user which ones and why (see excluded[].compliance_status; '
            . 'no_contact_info means that person has no email on file), even in a one-line summary. '
            . 'Never state or imply that everyone requested got the email.';
    }
}
