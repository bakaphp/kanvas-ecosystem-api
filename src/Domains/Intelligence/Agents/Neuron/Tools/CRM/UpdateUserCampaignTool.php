<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Baka\Support\Str;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Actions\UpdateUserCampaignAction;
use Kanvas\Guild\Campaigns\DataTransferObject\AudienceCriteria;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Support\UserCampaignGate;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresPersonPresent;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\ParsesFutureDate;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\ResolvesCampaignForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\GuardsAdminForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\RequiresHumanCaller;
use Kanvas\Intelligence\Tools\Traits\AnnouncesAgentEdits;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;
use Throwable;

#[AgentTool(name: 'Update User Campaign', category: 'crm')]
class UpdateUserCampaignTool extends Tool implements RequiresPersonPresent, RequiresSystemAgent
{
    use AnnouncesAgentEdits;
    use GuardsAdminForTool;
    use HasKanvasContext;
    use ParsesFutureDate;
    use ReportsToolOutcome;
    use RequiresHumanCaller;
    use ResolvesCampaignForTool;
    use TrackByInputs;

    private const string SEND_ON_APPROVAL = 'now';
    private const string NOT_CHANGED = 'Say plainly that the campaign was NOT changed.';

    protected string $name = 'update_user_campaign';

    protected ?string $description = 'Change an email campaign to the app\'s registered users while it is still waiting for approval: '
        . 'its subject, template, button, preview text, send time or which users get it. Not for CRM contacts, leads '
        . 'or staff campaigns. Pass only what changes. The approver is asked again, because what they were asked to '
        . 'approve is no longer what would go out; new filters also build the audience again. Refused once the '
        . 'campaign is approved, sending, finished or cancelled. It never approves or sends anything. Admin-only, '
        . 'and only when a person asks.';

    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'campaign_id',
                type: PropertyType::INTEGER,
                description: 'The campaign id.',
                required: true,
            ),
            new ToolProperty(
                name: 'subject',
                type: PropertyType::STRING,
                description: 'New subject line.',
                required: false,
            ),
            new ToolProperty(
                name: 'template_name',
                type: PropertyType::STRING,
                description: 'Name of another existing email template to send instead.',
                required: false,
            ),
            new ToolProperty(
                name: 'filters',
                type: PropertyType::STRING,
                description: 'JSON object that REPLACES all the filters, e.g. {"verified_email":true}. Keys: '
                    . 'verified_email, registered_from, registered_to, active_since, roles. {} is every active user.',
                required: false,
            ),
            new ToolProperty(
                name: 'schedule_at',
                type: PropertyType::STRING,
                description: 'New future date-time (e.g. "2026-08-10 09:00"), or "now" to send as soon as it is approved.',
                required: false,
            ),
            new ToolProperty(
                name: 'cta_url',
                type: PropertyType::STRING,
                description: 'New http or https link for the template button.',
                required: false,
            ),
            new ToolProperty(
                name: 'cta_label',
                type: PropertyType::STRING,
                description: 'New text for the template button.',
                required: false,
            ),
            new ToolProperty(
                name: 'preheader',
                type: PropertyType::STRING,
                description: 'New preview text shown next to the subject in the inbox.',
                required: false,
            ),
        ];
    }

    public function __invoke(
        ?int $campaign_id = null,
        ?string $subject = null,
        ?string $template_name = null,
        ?string $filters = null,
        ?string $schedule_at = null,
        ?string $cta_url = null,
        ?string $cta_label = null,
        ?string $preheader = null,
    ): array {
        if ($denied = $this->requireRequestingAdminOrError()) {
            return $this->denied($denied['message']);
        }

        $caller = $this->humanCallerOrDenial(
            'change a campaign to the app users',
            self::NOT_CHANGED . ' Only a person can ask for this, from their own chat.'
        );

        if (is_array($caller)) {
            return $caller;
        }

        if ($campaign_id === null || $campaign_id <= 0) {
            return $this->invalidArgs('campaign_id is required.');
        }

        $campaign = $this->resolveCampaignOrError($campaign_id);

        if (is_array($campaign)) {
            return $campaign;
        }

        try {
            $changes = $this->changes(
                [
                    'subject' => $subject,
                    'template_name' => $template_name,
                    'cta_url' => $cta_url,
                    'cta_label' => $cta_label,
                    'preheader' => $preheader,
                ],
                Str::trimToNull($filters),
                Str::trimToNull($schedule_at)
            );

            if ($changes === []) {
                return $this->invalidArgs('Pass at least one thing to change.', guidance: self::NOT_CHANGED);
            }

            new UserCampaignGate($this->app)->assertMayCreateCampaigns($this->company);
            $updated = new UpdateUserCampaignAction($campaign, $changes)->execute();
            $this->announceAgentEdit($updated);
        } catch (ModelNotFoundException) {
            return $this->notFound(
                ['template_name' => $template_name],
                'No template with that name exists for this company. ' . self::NOT_CHANGED
            );
        } catch (ValidationException $e) {
            return $this->denied($e->getMessage(), guidance: self::NOT_CHANGED);
        } catch (Throwable $e) {
            report($e);

            return $this->failed(
                'The campaign could not be changed: ' . $e->getMessage(),
                ['campaign_id' => $campaign_id],
                guidance: 'Read the campaign history before saying whether it changed.'
            );
        }

        return $this->ok(
            [
                'campaign_id' => $updated->getId(),
                'campaign_status' => $updated->status,
                'changed' => array_keys($changes),
                'subject' => $updated->subject,
                'template_name' => $updated->template_name,
                'scheduled_at' => $updated->scheduled_at?->toIso8601String(),
            ],
            $updated->status === CampaignStatusEnum::BUILDING->value
                ? 'Changed. The audience is being built again and then it waits for a new approval; nothing was sent.'
                : 'Changed. It waits for a new approval and nothing was sent. The person can review and approve it on '
                    . 'the campaigns page.'
        );
    }

    /**
     * @param array<string, ?string> $texts
     * @return array<string, mixed>
     */
    private function changes(array $texts, ?string $filters, ?string $scheduleAt): array
    {
        $changes = array_filter(
            array_map(Str::trimToNull(...), $texts),
            static fn (?string $text): bool => $text !== null
        );

        if ($filters !== null) {
            $changes['filters'] = AudienceCriteria::fromJson($filters);
        }

        if ($scheduleAt !== null) {
            $changes['scheduled_at'] = strtolower($scheduleAt) === self::SEND_ON_APPROVAL
                ? null
                : $this->futureDateOrNull($scheduleAt);
        }

        return $changes;
    }
}
