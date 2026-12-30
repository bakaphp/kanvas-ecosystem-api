<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Baka\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Actions\LaunchCampaignAction;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignDraft;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\GuardsAdminForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;

/**
 * Sends (or schedules) a batch SMS/email to a set of leads — the CONFIRMED send step of the manager
 * batch flow. Only call this AFTER the manager has reviewed the recipient list from find_leads_by_traits
 * and explicitly approved both the recipients and the message. It never composes its own audience: it
 * takes explicit lead_ids, re-checks every one server-side (opted-out / do-not-contact / undeliverable /
 * duplicate are dropped no matter what is passed), records a campaign, and fans the send out on a queue.
 * Recipients are resolved from each lead's own deliverable contact — you cannot send to a free-typed
 * address or number. Admin-only.
 */
#[AgentTool(name: 'Send Batch Message', category: 'crm')]
class SendBatchMessageTool extends Tool
{
    use GuardsAdminForTool;
    use HasKanvasContext;
    use ReportsToolOutcome;

    protected string $name = 'send_batch_message';

    protected ?string $description = 'CRM records only; people who registered in the app are not reached by this. '
        . 'Send or schedule a batch SMS or email to specific leads by id — the confirmed send step. '
        . 'Pass the eligible lead_ids from find_leads_by_traits (comma-separated) after the manager approved '
        . 'the list and the message. Provide schedule_at (a future date-time) to schedule instead of sending '
        . 'now. The tool re-verifies eligibility, so opted-out / do-not-contact / undeliverable / duplicate '
        . 'leads are excluded even if passed. Do NOT call this from the initial request — the manager must '
        . 'confirm recipients and message first. Admin-only, and only for a segment the manager approved: never '
        . 'use it to send or schedule a message to the one lead a person is working on.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(name: 'lead_ids', type: PropertyType::STRING, description: 'Comma-separated lead ids to message, e.g. "12,45,88".', required: true),
            new ToolProperty(name: 'channel', type: PropertyType::STRING, description: 'sms or email.', required: true),
            new ToolProperty(
                name: 'message',
                type: PropertyType::STRING,
                description: 'The message body. Tags such as {{ people.firstname }} are filled in for each recipient.',
                required: true,
            ),
            new ToolProperty(name: 'subject', type: PropertyType::STRING, description: 'Email subject line (email channel only).', required: false),
            new ToolProperty(name: 'schedule_at', type: PropertyType::STRING, description: 'Optional future date-time (e.g. "2026-08-10 09:00") to schedule the send. Omit to send now.', required: false),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        string $lead_ids,
        string $channel,
        string $message,
        ?string $subject = null,
        ?string $schedule_at = null,
    ): array {
        if ($denied = $this->requireAdminOrError()) {
            return $this->denied($denied['message'], ['status' => 'error', 'message' => $denied['message']]);
        }

        $ids = CampaignDraft::ids(explode(',', $lead_ids));
        if ($ids === []) {
            $error = 'Provide at least one valid lead id.';

            return $this->invalidArgs($error, ['status' => 'error', 'message' => $error]);
        }

        try {
            $launch = new LaunchCampaignAction(new CampaignDraft(
                app: $this->app,
                company: $this->company,
                user: $this->user,
                message: trim($message),
                channel: strtolower(trim($channel)),
                subject: Str::trimToNull($subject),
                scheduledAt: CampaignDraft::scheduledAt($schedule_at),
                agent: $this->contextAgent(),
                leadIds: $ids,
            ))->execute();
        } catch (ValidationException $e) {
            return $this->invalidArgs($e->getMessage(), ['status' => 'error', 'message' => $e->getMessage()]);
        }

        $campaign = $launch->campaign;
        if ($campaign === null) {
            return $this->noop(
                [
                    'status' => 'error',
                    'message' => 'None of the given leads are eligible to contact on this channel — nothing was sent.',
                    'excluded' => $launch->audience->excluded,
                ],
                'No campaign was created. Tell the manager which leads and why (see excluded[].compliance_status).',
            );
        }

        return $this->ok(
            [
                'status' => 'success',
                'campaign_id' => $campaign->getId(),
                'campaign_uuid' => $campaign->uuid,
                'campaign_status' => $campaign->status,
                'scheduled_at' => $campaign->scheduled_at?->toIso8601String(),
                'recipients_queued' => count($launch->audience->eligible),
                'excluded_count' => count($launch->audience->excluded),
            ],
            $campaign->scheduled_at !== null
                ? 'Campaign scheduled. Tell the manager it will send at the scheduled time to the queued recipients; '
                    . 'excluded leads were not included. They can review results later with get_batch_history.'
                : 'Campaign queued and sending now to the eligible recipients; excluded leads were skipped. '
                    . 'Results (sent/failed/skipped) become available via get_batch_history.',
        );
    }
}
