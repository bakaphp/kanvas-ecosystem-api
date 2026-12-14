<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Baka\Support\Str;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Actions\CreateUserCampaignAction;
use Kanvas\Guild\Campaigns\Actions\SendCampaignTestEmailsAction;
use Kanvas\Guild\Campaigns\DataTransferObject\AudienceCriteria;
use Kanvas\Guild\Campaigns\DataTransferObject\UserCampaign as UserCampaignData;
use Kanvas\Guild\Campaigns\Services\UserCampaignAudienceService;
use Kanvas\Guild\Campaigns\Support\AudiencePreview;
use Kanvas\Guild\Campaigns\Support\UserCampaignGate;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresPersonPresent;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\ParsesFutureDate;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\GuardsAdminForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\RequiresHumanCaller;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesCompanyUserForTool;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Users\Models\Users;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;
use Throwable;

#[AgentTool(name: 'Create User Campaign', category: 'crm')]
class CreateUserCampaignTool extends Tool implements RequiresPersonPresent, RequiresSystemAgent
{
    use GuardsAdminForTool;
    use HasKanvasContext;
    use ParsesFutureDate;
    use ReportsToolOutcome;
    use RequiresHumanCaller;
    use ResolvesCompanyUserForTool;

    protected string $name = 'create_user_campaign';

    protected ?string $description = 'Send ONE email campaign to the app\'s own registered users: the people who signed up in the '
        . 'app, either all of them or a slice picked by profile filters. Not for CRM contacts, leads or staff; '
        . 'those are other audiences. If the person says "our clients", "our customers" or "everyone" and it is '
        . 'not clear whether they mean the app\'s registered users or CRM contacts, ask which before calling. '
        . 'You never pass user ids or addresses: the audience is built from the filters and every user is '
        . 'checked again at send time (muted marketing, bounced, do-not-contact, inactive, banned are left out). '
        . 'ALWAYS call first with test_to set to the requesting teammate\'s email: that returns the audience '
        . '(users counted, a few masked samples, who is left out and why), sends them the email twice, once with '
        . 'a first name and once with an empty one, and creates NOTHING. Only after they approve call again '
        . 'without test_to: it creates the campaign, builds the audience in the background and then waits for an '
        . 'approver; nothing goes out before that approval. That call returns no count: the audience size arrives '
        . 'with the approval request and in the campaign history. The template must already exist and carry its unsubscribe link '
        . '({{ unsubscribe_url }}), or the call is refused. filters is a JSON object string with any of '
        . 'verified_email (true or false), registered_from, registered_to, active_since (dates), roles (list of '
        . 'role names); omit it for every active user. Set schedule_at only when the person gave a date. '
        . 'Admin-only, and only when a person asks.';

    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'template_name',
                type: PropertyType::STRING,
                description: 'Name of the existing email template to send. It renders with recipient.firstname, '
                    . 'recipient.lastname, campaign.cta_url, campaign.cta_label and campaign.preheader.',
                required: true,
            ),
            new ToolProperty(
                name: 'subject',
                type: PropertyType::STRING,
                description: 'Email subject line, the same for every user.',
                required: true,
            ),
            new ToolProperty(
                name: 'filters',
                type: PropertyType::STRING,
                description: 'Optional JSON object choosing which users, e.g. {"verified_email":true,"registered_from":"2026-01-01"}. '
                    . 'Keys: verified_email, registered_from, registered_to, active_since, roles. Omit for every active user.',
                required: false,
            ),
            new ToolProperty(
                name: 'schedule_at',
                type: PropertyType::STRING,
                description: 'Optional future date-time (e.g. "2026-08-10 09:00") when sending starts after approval. Omit to start as soon as it is approved.',
                required: false,
            ),
            new ToolProperty(
                name: 'test_to',
                type: PropertyType::STRING,
                description: 'Email of a user in this company. When set, the audience is only counted, that user '
                    . 'gets two test emails and no campaign is created.',
                required: false,
            ),
            new ToolProperty(
                name: 'cta_url',
                type: PropertyType::STRING,
                description: 'Optional http or https link for the template button.',
                required: false,
            ),
            new ToolProperty(
                name: 'cta_label',
                type: PropertyType::STRING,
                description: 'Optional text for the template button.',
                required: false,
            ),
            new ToolProperty(
                name: 'preheader',
                type: PropertyType::STRING,
                description: 'Optional preview text shown next to the subject in the inbox.',
                required: false,
            ),
        ];
    }

    public function __invoke(
        ?string $template_name = null,
        ?string $subject = null,
        ?string $filters = null,
        ?string $schedule_at = null,
        ?string $test_to = null,
        ?string $cta_url = null,
        ?string $cta_label = null,
        ?string $preheader = null,
    ): array {
        if ($denied = $this->requireRequestingAdminOrError()) {
            return $this->denied($denied['message']);
        }

        $caller = $this->humanCallerOrDenial(
            'send a campaign to the app users',
            'Say plainly that NOTHING was sent or created. Only a person can ask for this, from their own chat.'
        );

        if (is_array($caller)) {
            return $caller;
        }

        $templateName = Str::trimToNull($template_name);
        $subject = Str::trimToNull($subject);

        if ($templateName === null || $subject === null) {
            return $this->invalidArgs('template_name and subject are both required.');
        }

        try {
            $criteria = AudienceCriteria::fromJson((string) Str::trimToNull($filters));
            $scheduledAt = $this->futureDateOrNull($schedule_at);
            $ctaUrl = $this->httpUrlOrNull($cta_url);
        } catch (Throwable $e) {
            return $this->invalidArgs(
                $e instanceof ValidationException
                    ? $e->getMessage()
                    : 'The filters could not be read: ' . $e->getMessage(),
                guidance: 'Nothing was sent or created.'
            );
        }

        $data = new UserCampaignData(
            app: $this->app,
            company: $this->company,
            user: $caller,
            templateName: $templateName,
            subject: $subject,
            criteria: $criteria,
            scheduledAt: $scheduledAt,
            ctaUrl: $ctaUrl,
            ctaLabel: Str::trimToNull($cta_label),
            preheader: Str::trimToNull($preheader),
        );

        try {
            return $this->process($data, Str::trimToNull($test_to));
        } catch (ModelNotFoundException) {
            return $this->notFound(
                ['template_name' => $templateName],
                sprintf(
                    'No template named "%s" exists for this company. Nothing was sent or created.',
                    $templateName
                )
            );
        } catch (ValidationException $e) {
            return $this->denied($e->getMessage(), guidance: 'Nothing was sent or created.');
        } catch (Throwable $e) {
            report($e);

            return $this->failed(
                'The campaign could not be prepared: ' . $e->getMessage(),
                guidance: 'Nothing was sent or created.'
            );
        }
    }

    private function process(UserCampaignData $data, ?string $testTo): array
    {
        $member = $testTo === null ? null : $this->resolveCompanyUserByEmail($testTo);

        if ($testTo !== null && $member === null) {
            return $this->denied(
                sprintf(
                    'test_to must be the email of a user in this company; "%s" is not one. Nothing was sent.',
                    $testTo
                ),
                guidance: 'Ask for a teammate email, or omit test_to to create the campaign itself.'
            );
        }

        $gate = new UserCampaignGate($this->app);
        $gate->assertMayMailAppUsers($this->company);
        $gate->assertHasApprovalPolicy($this->company);

        return $member instanceof Users
            ? $this->dryRun($data, $member, $gate)
            : $this->create($data);
    }

    private function dryRun(UserCampaignData $data, Users $member, UserCampaignGate $gate): array
    {
        $preview = new UserCampaignAudienceService($this->app, $this->company, $data->criteria)->preview();
        $gate->assertWithinSizeCap($preview->eligible);

        if ($preview->eligible === 0) {
            return $this->noop(
                $this->audience($preview),
                'No user is eligible for these filters, so no test was sent and creating the campaign would '
                . 'be cancelled. Tell the person who was left out and why.'
            );
        }

        $sent = new SendCampaignTestEmailsAction(
            $data,
            $member,
            $preview->samples[0]['first_name'] ?? null
        )->execute();

        return $this->ok(
            [
                ...$this->audience($preview),
                'test_sent_to' => $member->email,
                'test_variants' => $sent['variants'],
                'has_unsubscribe_footer' => $sent['unsubscribe_footer'],
            ],
            'Two test emails went to that teammate and NO campaign was created. '
            . ($sent['unsubscribe_footer']
                ? 'Ask them to check both, then call again without test_to to create the campaign.'
                : 'The template has no unsubscribe link, so creating the campaign will be refused until it does.')
        );
    }

    private function create(UserCampaignData $data): array
    {
        $campaign = new CreateUserCampaignAction($data)->execute();

        return $this->ok(
            [
                'campaign_id' => $campaign->getId(),
                'campaign_uuid' => $campaign->uuid,
                'campaign_status' => $campaign->status,
                'audience' => 'app users',
                'scheduled_at' => $data->scheduledAt?->toIso8601String(),
            ],
            'Campaign created and its audience is being built in the background. It then waits for approval; '
            . 'nothing is sent until an approver says yes. No count is known yet: it arrives with the approval '
            . 'request and in the campaign history. If the audience is empty or above the size limit the '
            . 'campaign is cancelled with the reason in its history.'
        );
    }

    private function audience(AudiencePreview $preview): array
    {
        return [
            'audience' => 'app users',
            'eligible_count' => $preview->eligible,
            'samples' => $preview->samples,
            'excluded_count' => $preview->excludedCount(),
            'excluded_by_reason' => $preview->exclusions,
        ];
    }

    private function httpUrlOrNull(?string $url): ?string
    {
        $url = Str::trimToNull($url);

        if ($url === null) {
            return null;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        if (filter_var($url, FILTER_VALIDATE_URL) === false || ! in_array($scheme, ['http', 'https'], true)) {
            throw new ValidationException('cta_url must be a full http or https link.');
        }

        return $url;
    }
}
