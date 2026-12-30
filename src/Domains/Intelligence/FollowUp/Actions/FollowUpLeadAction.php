<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\FollowUp\Actions;

use Baka\Support\DateHelper;
use Carbon\CarbonInterface;
use Carbon\CarbonInterval;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Messages\Actions\HandConversationToPersonAction;
use Kanvas\Communication\Messages\Actions\LinkDeliveryMessageAction;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Twilio\Enums\ConfigurationEnum as TwilioConfigurationEnum;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Actions\Communication\SendMessageToLeadAction;
use Kanvas\Guild\Leads\Actions\RecordLeadNoteAction;
use Kanvas\Guild\Leads\Enums\LeadCommunicationChannelEnum;
use Kanvas\Guild\Leads\Handoffs\Models\Handoff;
use Kanvas\Guild\Leads\Handoffs\Services\HandoffSettingService;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\CrmLeadSourceSynchronizer;
use Kanvas\Guild\Leads\Services\LeadChannelService;
use Kanvas\Guild\Leads\Services\SmsOptOutNoticeService;
use Kanvas\Intelligence\Actions\HandOffAction;
use Kanvas\Intelligence\Agents\Actions\Chat\AgentChatKernel;
use Kanvas\Intelligence\Agents\Actions\Outreach\BootstrapChannelForLeadAction;
use Kanvas\Intelligence\Agents\DataTransferObject\AgentSendDecision;
use Kanvas\Intelligence\Agents\Exceptions\AgentReplySkippedException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\FollowUp\DataTransferObject\ChannelConfig;
use Kanvas\Intelligence\FollowUp\DataTransferObject\FollowUpConfig;
use Kanvas\Intelligence\FollowUp\DataTransferObject\FollowUpOutcome;
use Kanvas\Intelligence\FollowUp\DataTransferObject\ManualFollowUpPlan;
use Kanvas\Intelligence\FollowUp\DataTransferObject\ResolvedChannel;
use Kanvas\Intelligence\FollowUp\Enums\ChannelSelectionEnum;
use Kanvas\Intelligence\FollowUp\Enums\ExhaustedActionEnum;
use Kanvas\Intelligence\FollowUp\Enums\FollowUpFailureReasonEnum;
use Kanvas\Intelligence\FollowUp\Enums\FollowUpModeEnum;
use Kanvas\Intelligence\FollowUp\Enums\LeadSourceSyncOutcomeEnum;
use Kanvas\Intelligence\FollowUp\Services\LeadFollowUpEligibilityService;
use Kanvas\Intelligence\FollowUp\Services\LeadOutboundChannelResolver;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Intelligence\Sessions\Services\SessionChannelService;
use Kanvas\NervousSystem\Ledger\Enums\EventStatusEnum;
use Kanvas\Social\Channels\Actions\CreateChannelAction;
use Kanvas\Social\Channels\DataTransferObject\Channel as ChannelDto;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Actions\CreateMessageAction as CreateSocialMessageAction;
use Kanvas\Social\Messages\DataTransferObject\AiChatMessagePayload;
use Kanvas\Social\Messages\DataTransferObject\MessageInput;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Services\MessageTypeService;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;
use Kanvas\Templates\Actions\RenderTemplateAction;
use Kanvas\Templates\Models\Templates;
use Kanvas\Templates\Support\TemplateSandbox;
use Kanvas\Workflow\Enums\WorkflowEnum;
use RuntimeException;
use Throwable;

/**
 * Brain of the v1 follow-up engine. Full pipeline + outcome semantics:
 * docs/intelligence/follow-up-v1-spec.md.
 *
 * `force: true` bypasses scheduling gates — for manual UI triggers.
 * `openSessionIfMissing: true` is for a caller that owns first contact, such as an external scheduler
 * whose lead was never reached out to. Manual plans also open their first session when due.
 */
final class FollowUpLeadAction
{
    private const int PLAN_STAGE_SLACK_MINUTES = 60;

    /** The company lets a follow-up that finds something pending hand off or wait instead of sending. Off unless set. */
    public const string PENDING_CHECK_SETTING = 'follow_up_pending_check';

    /** However far ahead the agent reads the customer's "later", the lead is looked at again by then. */
    private const int MAX_SUPPRESSED_DAYS = 30;

    /** After these the lead is exhausted as handed off, like one never reminded: the overdue alert has it. */
    private const int MAX_HANDOFF_REMINDERS = 3;

    private const string AGENT_TURN_FAILED = 'The AI could not finish this turn. It is tried again on the next run.';

    public function __construct(
        protected readonly Apps $app,
        protected readonly Companies $company,
        protected readonly Lead $lead,
        protected readonly Agent $agent,
        protected readonly bool $force = false,
        protected readonly ?CrmLeadSourceSynchronizer $synchronizer = null,
        protected readonly bool $openSessionIfMissing = false,
    ) {
    }

    public function execute(): FollowUpOutcome
    {
        $eligibility = new LeadFollowUpEligibilityService();
        $repliedReason = $eligibility->concludeRepliedPlan($this->lead);
        if ($repliedReason !== null) {
            return $this->skip($repliedReason);
        }

        $config = $eligibility->configFor($this->lead);
        $skipReason = $eligibility->skipReason($this->lead, $config);
        if ($skipReason !== null) {
            return $this->skip($skipReason);
        }

        $plan = $config->plan;

        if ($this->lead->getFollowUpStateCount() >= $config->maxRetries) {
            if ($plan !== null) {
                return $this->exhaustPlan();
            }

            if ($config->exhaustedAction === ExhaustedActionEnum::ADVANCE && $this->advanceLeadStage()) {
                // The stage observer resets the count and wait window. Do not exhaust the new stage.
                return $this->skip('max_retries_stage_advanced');
            }

            return $this->exhaust('max_retries');
        }

        // Handoff is terminal — operator must reset follow_up_state to bring
        // the lead back into the automated flow even if the handoff clears.
        if ($eligibility->isHandedOff($this->lead)) {
            $waiting = $plan === null && $this->checksPending() ? Handoff::openFor($this->lead) : null;
            if ($waiting !== null && $waiting->reminders_count < self::MAX_HANDOFF_REMINDERS) {
                return $this->remindOfOpenHandoff($waiting, $config);
            }

            if ($plan !== null) {
                new EndLeadFollowUpPlanAction($this->lead, ManualFollowUpPlan::REASON_HANDED_OFF)->execute();
            }

            return $this->exhaust('handed_off');
        }

        $pausedReason = $eligibility->pausedReason($this->lead);
        if ($pausedReason !== null) {
            return $this->skip($pausedReason);
        }

        // The stage path meets a deactivated agent inside the kernel call; a fixed-body plan never calls
        // it, so the same refusal, with the same `agent_skipped:` reason, has to happen here.
        if ($plan !== null && ! $this->agent->is_active) {
            return $this->skip(sprintf('agent_skipped: Agent %d is deactivated', $this->agent->getId()));
        }

        // Channel resolution lives on the Lead's contacts
        $candidates = new LeadOutboundChannelResolver()->resolve($this->lead, $config);
        if ($candidates === []) {
            return $this->skip(FollowUpFailureReasonEnum::NO_REACHABLE_CHANNEL->value);
        }

        // Before the session: a touch that is not due yet must not open a conversation, and it is a
        // wait, not a `no_session` failure in the daily summary.
        $waitReason = $this->force ? null : (
            $eligibility->tooSoonReason($this->lead, $config)
            ?? $eligibility->outsideWorkHoursReason($this->lead, $config)
        );
        if ($waitReason !== null) {
            return $this->skip($waitReason);
        }

        $session = $this->resolveSession();
        if (! $session && ($this->openSessionIfMissing || $plan !== null)) {
            [, $session] = new BootstrapChannelForLeadAction(
                $this->lead,
                $candidates[0]->channelType,
                (string) $candidates[0]->contact->value,
                $this->agent
            )->execute();
        }

        if (! $session) {
            return $this->skip(FollowUpFailureReasonEnum::NO_SESSION->value);
        }

        $targets = $this->selectTargets($candidates, $config);

        // Only a plan stored with a fixed body skips the agent; one set with a prompt is written by it.
        return $plan?->body !== null
            ? $this->sendPlanTouch(
                $plan,
                $config,
                $session,
                $targets,
            )
            : $this->sendStageTouch(
                $config,
                $session,
                $targets,
                $eligibility,
            );
    }

    /**
     * @param ResolvedChannel[] $targets
     */
    private function sendStageTouch(
        FollowUpConfig $config,
        Session $session,
        array $targets,
        LeadFollowUpEligibilityService $eligibility,
    ): FollowUpOutcome {
        $plan = $config->plan;
        // The primary target drives the prompt; fan-out sends the same body to every target.
        $primary = $targets[0];
        $channelType = $primary->channelType;
        [$template, $metaTemplate, $skipReason] = $this->resolveTemplateForChannel(
            $channelType,
            $config->channelByType($channelType),
            $eligibility->getLastInboundAt($this->lead)
        );

        if ($skipReason !== null) {
            return $this->skip($skipReason);
        }

        $missingLinks = implode(', ', $this->missingLinks($template));
        if ($missingLinks !== '') {
            return $this->skipWithNote(
                FollowUpFailureReasonEnum::LINK_MISSING->value . ': ' . $missingLinks,
                'Follow-up not sent: this step needs a link the lead does not have (' . $missingLinks . ').'
            );
        }

        // Every free gate has passed; this is the last stop before money is spent (a CRM call,
        // then the agent). Pull the lead's source state now, never earlier.
        $sourceOutcome = $this->syncLeadSource();
        if ($sourceOutcome !== null) {
            return $sourceOutcome;
        }

        $silenceMin = $eligibility->silenceMinutes($this->lead);
        $prompt = $this->buildAgentPrompt(
            $config,
            $channelType,
            $template?->name,
            $template !== null
                ? $this->renderTemplateWithMessage($template, '[agent message slot]')
                : $this->renderDefaultStyleReference($channelType),
            $metaTemplate,
            $silenceMin
        );

        // What the agent decides is about the conversation as it was when it was asked.
        $askedAt = Carbon::now();
        $raw = null;

        try {
            $raw = new AgentChatKernel(
                agent: $this->agent,
                session: $session,
                message: $prompt,
                user: $this->company->getAiAgentUserOrFail(),
                currentLead: $this->lead,
                // With a source channel the kernel threads the run by the session entity (the lead's
                // person), so the rollup store loads the person's whole cross-session history instead
                // of this cron session's few messages — the same pattern as channel responders.
                sourceChannel: $session->channel,
                persistConversation: false,
                // The prompt is the follow-up template, not the lead's words. Kept out of memory so a
                // later turn cannot recall it as a request; the sent follow-up is stored on the lead.
                privateUserTurn: true,
                // Nobody reads this reply: a failed turn is a skip, never prose to parse as a decision.
                fallbackOnFailure: false,
            )->execute();
            $result = AgentSendDecision::parse($raw);
        } catch (AgentReplySkippedException $e) {
            // Caught ahead of Throwable: the wrap below reports a fresh RuntimeException, so the
            // skip's ShouldntReport marker would be lost and every tick of a deactivated agent
            // would post a 3000-char prompt dump to Sentry.
            return $this->skip('agent_skipped: ' . $e->getMessage());
        } catch (Throwable $e) {
            // Wrap with lead/tenant/prompt context so Sentry has everything
            // needed to debug a bad LLM response without manual SQL.
            report(new RuntimeException(
                sprintf(
                    "Follow-up agent failure for lead %d (app=%d company=%d stage=%s agent=%d)\n"
                    . "Error: %s\n"
                    . "--- PROMPT (first 3000 chars) ---\n%s",
                    $this->lead->getId(),
                    $this->app->getId(),
                    $this->company->getId(),
                    (string) $this->lead->pipeline_stage_id,
                    $this->agent->getId(),
                    $e->getMessage(),
                    mb_substr($prompt, 0, 3000),
                ),
                0,
                $e,
            ));

            // The team reads the reason: an answer we could not use is shown, a provider's raw error is not.
            return $this->skip(
                FollowUpFailureReasonEnum::AGENT_CALL_FAILED->value . ': '
                . ($raw === null ? self::AGENT_TURN_FAILED : $e->getMessage())
            );
        }

        // A plan moves the stage on its own schedule, so for one an advance without a message is a decline.
        $declined = $plan !== null
            ? ! $result->send || $result->message === null
            : ! $result->send && ! $result->advanceStage;

        // Before the stage moves: a lead waiting on someone is not one that reached its goal.
        $pending = $plan === null && ! $result->send ? $this->settlePending($result, $askedAt) : null;

        if ($pending !== null || $declined) {
            // Agent's "no this turn" is timing feedback, NOT terminal.
            // Skip and let the next cron tick re-evaluate. Terminal exhaustion
            // is operator territory (max_retries hit, handed_off flag, or
            // explicit resetLeadFollowUp). The agent never permanently kills
            // a lead. See FollowUp CLAUDE.md.
            return $this->skip($pending ?? 'agent: ' . ($result->reason ?? 'declined'));
        }

        $sent = null;
        if ($result->send && $result->message !== null) {
            $resolvedBody = $this->resolveOutboundBody($template, $result->message);
            if ($resolvedBody === null) {
                return $this->skipWithNote(FollowUpFailureReasonEnum::TEMPLATE_RENDER_FAILED->value, 'Follow-up not sent: its template failed to render.');
            }

            $sent = $this->dispatchToTargets($session, $targets, $resolvedBody);
            // A refused send must not use up one of the attempts the person asked for.
            if ($plan !== null && ! $sent['all_succeeded']) {
                return FollowUpOutcome::error(FollowUpFailureReasonEnum::SEND_FAILED->value);
            }

            // One touch = one bump regardless of N channels dispatched.
            $this->lead->bumpFollowUp($sent['channels'], $template?->name);
        }

        $advanced = $plan !== null
            ? $this->advancePlanStageWhenDue($plan)
            : $result->advanceStage && $this->advanceLeadStage();

        $outcome = $this->completeTouch(
            sent: $sent,
            primary: $primary,
            config: $config,
            templateName: $template?->name,
            metaTemplate: $metaTemplate,
            reason: $result->reason,
            advanced: $advanced,
        );

        if ($plan !== null) {
            $this->endPlanWhenSpent($plan);
        }

        return $outcome;
    }

    /**
     * A fixed body bypasses templates and the agent.
     *
     * @param ResolvedChannel[] $targets
     */
    private function sendPlanTouch(
        ManualFollowUpPlan $plan,
        FollowUpConfig $config,
        Session $session,
        array $targets,
    ): FollowUpOutcome {
        $sourceOutcome = $this->syncLeadSource();
        if ($sourceOutcome !== null) {
            return $sourceOutcome;
        }

        $sent = $this->dispatchToTargets($session, $targets, $plan->body);
        if (! $sent['all_succeeded']) {
            return FollowUpOutcome::error(FollowUpFailureReasonEnum::SEND_FAILED->value);
        }

        $this->lead->bumpFollowUp($sent['channels'], null);

        $outcome = $this->completeTouch(
            sent: $sent,
            primary: $targets[0],
            config: $config,
            reason: 'plan',
            advanced: $this->advancePlanStageWhenDue($plan),
        );

        $this->endPlanWhenSpent($plan);

        return $outcome;
    }

    /**
     * A plan's touch stands for the stage's own once that stage was due: the lead then moves on, one
     * stage per touch, so when the plan ends the drip resumes on the day it is on instead of where it
     * was left. Only a stage that advances by itself is walked; a funnel stage waits for a person.
     * The slack is one dispatch pass, or a touch a few minutes early would cost the stage a whole day.
     */
    private function advancePlanStageWhenDue(ManualFollowUpPlan $plan): bool
    {
        $stage = $this->lead->stage;
        $stageConfig = $stage !== null ? FollowUpConfig::fromStage($stage) : null;

        if (
            $stageConfig === null
            || ! $stageConfig->enabled
            || $stageConfig->mode !== FollowUpModeEnum::TIME_BASED
            || $stageConfig->timeBased === null
            || $stageConfig->exhaustedAction !== ExhaustedActionEnum::ADVANCE
        ) {
            return false;
        }

        $waitedMinutes = $plan->stageClock()->diffInMinutes(Carbon::now());
        if ($waitedMinutes < $stageConfig->timeBased->intervalMinutes - self::PLAN_STAGE_SLACK_MINUTES) {
            return false;
        }

        return $this->advanceLeadStage();
    }

    /**
     * The last successful attempt ends the plan on the spot rather than on the next hourly pass.
     */
    private function endPlanWhenSpent(ManualFollowUpPlan $plan): void
    {
        if ($this->lead->getFollowUpStateCount() >= $plan->maxAttempts) {
            new EndLeadFollowUpPlanAction($this->lead, ManualFollowUpPlan::REASON_EXHAUSTED)->execute();
        }
    }

    /**
     * Persists and sends one body to every target. The primary target's body is the one reported,
     * as it actually shipped (the SMS opt-out clause may have been added).
     *
     * @param ResolvedChannel[] $targets
     * @return array{body: string, message: Message, channels: string[], all_succeeded: bool, any_succeeded: bool}
     */
    private function dispatchToTargets(Session $session, array $targets, string $resolvedBody): array
    {
        $sentBody = null;
        $primaryMessage = null;
        $channels = [];
        $allSucceeded = true;
        $anySucceeded = false;

        foreach ($targets as $target) {
            $body = $this->withSmsOptOutNotice($target, $resolvedBody);
            $message = $this->persistMessage($session, $target, $body);
            $succeeded = $this->dispatchOutbound(
                $target->channelType,
                $body,
                $target->contact,
                $message
            );
            $allSucceeded = $allSucceeded && $succeeded;
            $anySucceeded = $anySucceeded || $succeeded;
            $channels[] = $target->channelType;
            $sentBody ??= $body;
            $primaryMessage ??= $message;
        }

        return [
            'body' => (string) $sentBody,
            'message' => $primaryMessage,
            'channels' => $channels,
            'all_succeeded' => $allSucceeded,
            'any_succeeded' => $anySucceeded,
        ];
    }

    /**
     * @param ResolvedChannel[] $candidates
     * @return ResolvedChannel[] single-element for pick-one strategies, all candidates for fan_out_all
     */
    private function selectTargets(array $candidates, FollowUpConfig $config): array
    {
        // STICKY_THEN_PRIORITY + AGENT_PICKS are aliased to PRIORITY_ONLY in v1 —
        // the session-marker sticky signal is unreliable in the new sales-agent
        // infra. v1.5 will implement sticky via last-inbound-message lookup.
        return match ($config->channelSelection) {
            ChannelSelectionEnum::FAN_OUT_ALL => $candidates,
            ChannelSelectionEnum::PRIORITY_ONLY,
            ChannelSelectionEnum::STICKY_THEN_PRIORITY,
            ChannelSelectionEnum::AGENT_PICKS => [$candidates[0]],
        };
    }

    private function resolveSession(): ?Session
    {
        $sessions = Session::query()
            ->where('is_deleted', 0)
            ->fromApp($this->app)
            ->fromCompany($this->company);

        if ($this->lead->people_id) {
            $session = (clone $sessions)
                ->where('entity_namespace', People::class)
                ->where('entity_id', $this->lead->people_id)
                ->withoutAiAssist()
                ->latest('id')
                ->first();

            if ($session !== null) {
                return $session;
            }
        }

        // TODO: Remove Lead session compatibility when SalesAssist uses the native People session flow.
        return $sessions
            ->where('entity_namespace', Lead::class)
            ->where('entity_id', $this->lead->getId())
            ->latest('id')
            ->first();
    }

    /**
     * @return array{0: ?Templates, 1: ?string, 2: ?string}  [template, metaTemplateName, skipReason]
     */
    private function resolveTemplateForChannel(
        string $channelType,
        ChannelConfig $channelConfig,
        ?Carbon $lastInboundAt,
    ): array {
        $template = null;
        if ($channelConfig->templateName !== null) {
            // Scoped to BOTH app+company so tenants can ship same-named templates.
            $template = Templates::query()
                ->where('name', $channelConfig->templateName)
                ->fromApp($this->app)
                ->fromCompany($this->company)
                ->notDeleted()
                ->first();

            if ($template === null) {
                return [null, null, 'template_not_found: ' . $channelConfig->templateName];
            }
        }

        if ($channelType !== 'whatsapp') {
            return [$template, null, null];
        }

        $within24h = $lastInboundAt !== null && $lastInboundAt->diffInHours(Carbon::now()) < 24;
        if ($within24h) {
            return [$template, null, null];
        }

        if ($template === null) {
            return [null, null, 'outside_24h_no_template'];
        }

        // Meta-registered name lives on the Templates row — `title` column OR
        // `whatsapp_meta_name` custom field (ops convention TBD).
        $metaName = $template->title ?: $template->get('whatsapp_meta_name');
        if (! is_string($metaName) || $metaName === '') {
            return [$template, null, 'outside_24h_no_meta_name'];
        }

        return [$template, $metaName, null];
    }

    /**
     * Prompt override hierarchy (broken override falls through to default):
     *   1. stage.config.follow_up.prompt_template
     *   2. company.config.follow_up_prompt_template
     *   3. built-in default
     */
    private function buildAgentPrompt(
        FollowUpConfig $config,
        string $channelType,
        ?string $templateName,
        ?string $templateBody,
        ?string $metaTemplate,
        int $silenceMin,
    ): string {
        $override = $config->promptTemplate ?? $this->company->get('follow_up_prompt_template');

        $context = [
            'lead' => $this->lead,
            'people' => $this->lead->people ?? null,
            'stage' => $this->lead->stage,
            'stage_name' => $this->lead->stage->name ?? 'unknown',
            'config' => $config,
            'channel' => $channelType,
            'template_name' => $templateName,
            'template_body' => $templateBody,
            'meta_template' => $metaTemplate,
            'template_locked' => $metaTemplate !== null,
            'silence_minutes' => $silenceMin,
            'follow_up_count' => $this->lead->getFollowUpStateCount(),
            'max_retries' => $config->maxRetries,
        ];

        if (is_string($override) && $override !== '') {
            try {
                $rendered = TemplateSandbox::render($override, $context);

                return $this->withPendingCheck($this->withPlanPrompt($rendered, $config), $config);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $this->withPendingCheck($this->withPlanPrompt($this->defaultAgentPrompt($context), $config), $config);
    }

    private function checksPending(): bool
    {
        return HandoffSettingService::isOn($this->lead, self::PENDING_CHECK_SETTING, default: false);
    }

    /**
     * Appended after the company's prompt like a plan's: the company prompt keeps its rules and its
     * output contract, and this only adds what to answer when the message should wait on someone.
     */
    private function withPendingCheck(string $prompt, FollowUpConfig $config): string
    {
        // A person's own plan is their instruction: the agent does not pause it or hand it off.
        if ($config->plan !== null || ! $this->checksPending()) {
            return $prompt;
        }

        return implode("\n", [
            $prompt,
            '',
            'Before deciding, check the conversation and the notes for something still pending:',
            '- A person of the team owes the customer something only they can give (a price, a trade-in value, '
                . 'an approval, a call back): do not send. Answer {"send": false, "pending": "'
                . AgentSendDecision::PENDING_SALESPERSON . '", "need": "<what is owed, named as your '
                . 'instructions name it>", "reason": "<what the customer is waiting for>"} and the team is told.',
            '- The customer asked for time or said when they will be back: do not send. Answer {"send": false, '
                . '"pending": "' . AgentSendDecision::PENDING_CUSTOMER . '", "resume_at": "<when to follow up '
                . 'again, ISO 8601 with its UTC offset>", "reason": "<what they said>"} and follow-ups wait until then.',
            'When nothing is pending, decide as usual.',
        ]);
    }

    /**
     * What a declined follow-up was waiting on, acted on: a person of the team is handed the lead,
     * or the follow-ups wait for the customer. Null when the agent named neither, so the decline
     * stays what it always was: try again on the next tick.
     */
    private function settlePending(AgentSendDecision $decision, Carbon $askedAt): ?string
    {
        if (! $this->checksPending()) {
            return null;
        }

        if ($decision->pending === AgentSendDecision::PENDING_SALESPERSON) {
            return $this->handOff(['need' => $decision->need, 'conversation_summary' => $decision->reason])
                ? 'pending_salesperson: ' . $decision->reason
                : null;
        }

        $resumeAt = $decision->pending === AgentSendDecision::PENDING_CUSTOMER
            ? DateHelper::tryParseCarbon($decision->resumeAt)
            : null;

        if ($resumeAt === null || $resumeAt->isPast()) {
            return null;
        }

        $this->lead->suppressFollowUpUntil(
            until: $resumeAt->min(Carbon::now()->addDays(self::MAX_SUPPRESSED_DAYS)),
            since: $askedAt,
        );

        return 'pending_customer: ' . $decision->reason;
    }

    /**
     * A lead still waiting on a person is not followed up and not given a second handoff: the people
     * on the open one are reminded, once per follow-up interval, until it is resolved or cancelled.
     */
    private function remindOfOpenHandoff(Handoff $handoff, FollowUpConfig $config): FollowUpOutcome
    {
        $lastTold = $handoff->last_reminded_at ?? $handoff->created_at;
        $pausedReason = new LeadFollowUpEligibilityService()->pausedReason($this->lead);

        if ($pausedReason !== null) {
            return $this->skip($pausedReason);
        }

        if ($lastTold->copy()->addMinutes($config->timeBased->intervalMinutes)->isFuture()) {
            return $this->skip('handoff_open');
        }

        $reminded = $this->handOff(
            [
                'handoff_type' => $handoff->handoff_type,
                // Its own urgency and time: a reminder with neither would count as a new normal
                // request and could bring an agreed time forward.
                'urgency' => $handoff->urgency->value,
                'due_at' => $handoff->due_at?->toIso8601String(),
                'conversation_summary' => 'The follow-up due now was not sent: this handoff is still waiting on a person.',
            ],
            resend: true,
        );

        return $this->skip($reminded ? 'handoff_reminded' : 'handoff_open');
    }

    /**
     * A handoff that could not go out is reported and the tick ends as a skip, so the next one tries
     * again: it must not fail the follow-up job.
     *
     * @param array<string, string|null> $params
     */
    private function handOff(array $params, bool $resend = false): bool
    {
        try {
            $result = new HandOffAction(
                lead: $this->lead,
                app: $this->app,
                params: array_filter($params),
                resend: $resend,
            )->execute();
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        // A handoff the company has turned off, or a duplicate, comes back without it: nobody was told.
        return ($result['success'] ?? false) === true;
    }

    /**
     * The person's prompt goes after the company's, never in its place: the company prompt carries
     * the dealer's rules and the output contract, and the person only decides what this message says.
     * Appended as text after rendering, so nothing a person typed is ever evaluated as a template.
     */
    private function withPlanPrompt(string $prompt, FollowUpConfig $config): string
    {
        $planPrompt = $config->plan?->prompt;
        if ($planPrompt === null) {
            return $prompt;
        }

        return implode("\n", [
            $prompt,
            '',
            'The person who owns this lead set their own follow-up plan for it. It replaces the stage follow-up while it runs.',
            'This is message ' . ($this->lead->getFollowUpStateCount() + 1) . ' of ' . $config->maxRetries . ' in their plan.',
            'Their instructions for these messages:',
            '---',
            $planPrompt,
            '---',
            'Their instructions decide WHAT this message says and win over any stage or day script above.',
            'Every other rule you were given still applies: compliance, opt-outs, tone, signature and the output format.',
            'advance_stage is ignored for this lead: the pipeline moves on its own schedule while the plan runs.',
        ]);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function defaultAgentPrompt(array $context): string
    {
        $templateLocked = (bool) $context['template_locked'];
        $templateName = $context['template_name'];
        $templateBody = $context['template_body'] ?? null;
        $silenceMin = (int) $context['silence_minutes'];

        $silenceLine = 'Time since latest stage entry, follow-up or message (creation time if none): ' . CarbonInterval::minutes($silenceMin)
            ->cascade()
            ->forHumans(['parts' => 1, 'syntax' => CarbonInterface::DIFF_ABSOLUTE]) . '.';

        // Defensive ?? despite the docblock — production configs can carry
        // null/bad timezone values; see feedback_validate_timezone_strings.
        $timezone = $this->company->timezone ?? 'UTC';
        $now = Carbon::now($timezone);
        $currentTimeLine = 'Current time: ' . $now->format('l, F j, Y — H:i') . ' (' . $timezone . ').'
            . ' Use this to interpret time-relative references in the conversation history'
            . ' (e.g. "Sunday", "tomorrow", "next week"). Relative dates mentioned in PRIOR'
            . ' messages may now be in the PAST — if so, acknowledge that and adjust.';

        $lines = [
            'Decide what to do for this lead in pipeline stage "' . $context['stage_name'] . '".',
            $currentTimeLine,
            $silenceLine,
            'Follow-up count so far in this stage: ' . $context['follow_up_count'] . ' of ' . $context['max_retries'] . '.',
            'Outbound channel: ' . $context['channel'] . '.',
            $templateName !== null
                ? 'Stage template configured: ' . $templateName . '.'
                : 'No stage-specific template — using a neutral default tone reference below.',
        ];

        if (is_string($templateBody) && $templateBody !== '') {
            $lines[] = '';
            $lines[] = 'Tone & voice reference (for STYLE only — greeting form, level of warmth, signature):';
            $lines[] = '---';
            $lines[] = $templateBody;
            $lines[] = '---';
            $lines[] = 'Use the reference for HOW to write (warmth, brevity, sign-off style) — NOT for WHAT to write.';
            $lines[] = '';
            $lines[] = 'The BODY MUST come from the actual conversation history:';
            $lines[] = '- If you previously asked a question, follow up on THAT specific question.';
            $lines[] = '- If you previously offered something (a call, a demo, a resource), reiterate that offer CONCRETELY by name.';
            $lines[] = '- If a specific topic was discussed (a product, a workflow, a system), reference it by name.';
            $lines[] = '- If the reference contains `[agent message slot]`, write only the inner content for that slot.';
            $lines[] = '';
            $lines[] = 'Do NOT use generic phrases like "wanted to circle back" or "anything I can help clarify" if you have specific context from prior turns. Generic check-ins are reserved for COLD leads with no conversation history.';
            $lines[] = '';
        }

        $lines[] = $templateLocked
            ? 'CONSTRAINT: outside WhatsApp 24h window. Use a tone consistent with the registered template (meta_name: ' . $context['meta_template'] . ').'
            : 'CONSTRAINT: inside WhatsApp 24h window (or non-WhatsApp). Free body allowed.';
        $lines[] = 'Use conversation history to decide should_respond / advance_stage / message / reason.';
        $lines[] = 'Respond with the JSON object only.';

        return implode("\n", $lines);
    }

    // Channel-specific neutral default. Used when the stage has no
    // template_name configured so the agent always has tone anchor copy
    // (a thin prompt with "no template" was making the LLM fall back to a
    // canned "I had a hiccup" deflection).
    private function renderDefaultStyleReference(string $channelType): string
    {
        $body = match ($channelType) {
            'email' => <<<'TWIG'
                Hi {{ people.firstname ?? 'there' }},

                Just wanted to follow up briefly. Let me know if there's anything I can help clarify or if there's a better time to connect.

                Best,
                {{ company.name }}
                TWIG,
            'sms', 'whatsapp' => <<<'TWIG'
                Hi {{ people.firstname ?? 'there' }}! Just checking in — happy to help whenever you have a minute.

                — {{ company.name }}
                TWIG,
            default => <<<'TWIG'
                Hi {{ people.firstname ?? 'there' }}, just following up on your interest. Let me know if I can help.

                — {{ company.name }}
                TWIG,
        };

        try {
            return TemplateSandbox::render($body, [
                'lead' => $this->lead,
                'people' => $this->lead->people ?? null,
                'company' => $this->company,
            ]);
        } catch (Throwable $e) {
            report($e);

            return 'Friendly, brief, professional check-in. Address by first name. Sign off as the company.';
        }
    }

    // Link templates must render even without an agent_message slot so the URL survives unchanged.
    // Other static templates only guide the agent's tone. Null means do not send.
    private function resolveOutboundBody(?Templates $template, string $agentMessage): ?string
    {
        if ($template === null) {
            return $agentMessage;
        }

        $body = (string) ($template->template ?? '');
        $usesLink = $this->templateUsesLink($template);
        if (! str_contains($body, 'agent_message') && ! $usesLink) {
            return $agentMessage;
        }

        $rendered = $this->renderTemplateWithMessage($template, $agentMessage);

        return $rendered ?? ($usesLink ? null : $agentMessage);
    }

    private function renderTemplateWithMessage(Templates $template, string $agentMessage): ?string
    {
        $body = (string) ($template->template ?? '');
        if ($body === '') {
            return null;
        }

        try {
            return new RenderTemplateAction($this->app, $this->company)->renderBody($template, $this->templateContext($agentMessage));
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * The links are the only custom field exposed: a template can print whatever reaches it, and lead
     * custom fields hold personal data.
     *
     * @return array<string, mixed>
     */
    private function templateContext(string $agentMessage): array
    {
        return [
            'lead' => $this->lead,
            'people' => $this->lead->people ?? null,
            'company' => $this->company,
            'agent_message' => $agentMessage,
            'follow_up_links' => $this->lead->getFollowUpLinks(),
        ];
    }

    private function templateUsesLink(?Templates $template): bool
    {
        return str_contains((string) ($template?->template ?? ''), 'follow_up_links');
    }

    /**
     * Twig renders a missing key as empty, so without this the message would go out ending on
     * "here:". Only sees the dotted form, `follow_up_links.name`.
     *
     * @return string[]
     */
    private function missingLinks(?Templates $template): array
    {
        preg_match_all('/follow_up_links\.(\w+)/', (string) ($template?->template ?? ''), $matches);
        if ($matches[1] === []) {
            return [];
        }

        return array_values(array_diff(
            array_unique($matches[1]),
            array_keys($this->lead->getFollowUpLinks())
        ));
    }

    /**
     * Forced runs only: the touch will not be retried, so a person needs to see it was lost. The
     * cron retries every hour and would write the same note each time.
     */
    private function skipWithNote(string $reason, string $note): FollowUpOutcome
    {
        if ($this->force) {
            new RecordLeadNoteAction($this->lead)->execute(body: $note, tag: 'follow-up-not-sent', isPublic: false);
        }

        return $this->skip($reason);
    }

    private function persistMessage(Session $session, ResolvedChannel $target, string $body): Message
    {
        $messageType = MessageTypeService::getOrCreate(
            $this->app,
            $this->messageTypeVerbFor($target->channelType)
        );

        $payload = new AiChatMessagePayload(
            content: $body,
            from_me: true,
            from_ia: true,
            session_id: $session->uuid,
            agent_id: (int) $this->agent->getId(),
            raw_data: $body,
        );

        // ->toArray() — DB driver can't string-convert a Data instance.
        $messageInput = MessageInput::from([
            'app' => $this->app,
            'company' => $this->company,
            'user' => $this->company->getAiAgentUserOrFail(),
            'type' => $messageType,
            'message' => $payload->toArray(),
            'is_public' => 1,
        ]);

        $message = new CreateSocialMessageAction(
            $messageInput,
            SystemModulesRepository::getByModelName(get_class($this->lead), $this->app),
            $this->lead->getId(),
        )->execute();

        // On the SMS/email/WhatsApp channel it was sent through, not the session's: a session opened
        // on email must not show an SMS follow-up in the email thread.
        $this->resolveTargetChannel($target)->addMessage($message);
        $message->addTag('followup');

        try {
            new LeadChannelService()->recordOnLeadAndPerson(
                $message,
                $this->lead,
                $this->company->getAiAgentUserOrFail()
            );
        } catch (Throwable $e) {
            report($e);
        }

        return $message;
    }

    /**
     * A CRM without webhooks never told us the lead was closed or sold, so ask it before we speak.
     * CRM calls are billed per request (Elead), which is why this sits behind every free gate and
     * why a lead that could not be verified skips the tick instead of being nudged. A pull can
     * close or mute the lead, so the gates it can flip run again on its result.
     */
    private function syncLeadSource(): ?FollowUpOutcome
    {
        if ($this->synchronizer === null) {
            return null;
        }

        $sync = new SyncLeadSourceBeforeFollowUpAction($this->lead, $this->synchronizer)->execute();

        return match (true) {
            $sync === LeadSourceSyncOutcomeEnum::FAILED => $this->skip(FollowUpFailureReasonEnum::CRM_SYNC_FAILED->value),
            $sync !== LeadSourceSyncOutcomeEnum::SYNCED => null,
            ! $this->lead->hasOpenLeadStatus() => $this->skip('lead_not_active'),
            new LeadFollowUpEligibilityService()->aiFollowUpDisabled($this->lead) => $this->skip('lead_follow_up_disabled'),
            $this->lead->isAiMuted() => $this->skip('ai_mode_off'),
            default => null,
        };
    }

    /**
     * Tenant hook for CRM connectors (Elead, VinSolutions, DealerSocket...) to mirror the touch
     * as a note or activity on their side. Fires only when something actually shipped; the
     * `lead.follow_up.sent` ledger event already records advance-only runs. `company` is read by
     * ProcessWorkflowEventAction to pick company-scoped rules, `app` is consumed before the
     * params reach the activity.
     */
    private function fireAfterFollowUpWorkflow(
        Message $message,
        string $body,
        array $channels,
        ?string $templateName,
        bool $advancedStage,
    ): void {
        try {
            $this->lead->fireWorkflow(
                WorkflowEnum::AFTER_FOLLOW_UP->value,
                true,
                [
                    'app' => $this->app,
                    'company' => $this->company,
                    'agent' => $this->agent,
                    'message' => $message,
                    'body' => $body,
                    'channels' => $channels,
                    'template' => $templateName,
                    'stage_id' => $this->lead->pipeline_stage_id,
                    'advanced_stage' => $advancedStage,
                ]
            );
        } catch (Throwable $e) {
            // The touch is already sent and bumped; a broken tenant rule must not fail the run.
            report($e);
        }
    }

    /**
     * The first outbound SMS of a conversation must carry the opt-out clause (same rule the
     * Twilio responders apply). "First" is judged on the lead's SMS channel, not the session
     * channel: the follow-up session may live on email/WhatsApp, and a prior email must not
     * suppress the clause on the first text. No SMS channel yet means nothing has been texted.
     */
    private function withSmsOptOutNotice(ResolvedChannel $target, string $body): string
    {
        if ($target->channelType !== LeadCommunicationChannelEnum::SMS->value) {
            return $body;
        }

        $smsChannel = $this->findTargetChannel($target);

        return $smsChannel === null
            ? SmsOptOutNoticeService::appendTo($body)
            : SmsOptOutNoticeService::appendIfFirstOutbound($smsChannel, $body);
    }

    /**
     * The protocol channel the connectors file this contact's conversation under (`twilio-<phone>`,
     * `email-<address>`, `wa-chat-<phone>-at-swhatsappnet`), whichever entity it was opened for.
     */
    private function findTargetChannel(ResolvedChannel $target): ?Channel
    {
        return Channel::query()
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->where('slug', $this->targetChannelSlug($target))
            ->where('is_deleted', 0)
            ->orderByDesc('last_message_id')
            ->first();
    }

    /**
     * A first touch on a channel opens it on the person, like the inbound connectors do, so the
     * conversation and the follow-up interval see it. A thread another lead owns goes to the person
     * too: left there, that lead's page shows this lead's follow-ups.
     */
    private function resolveTargetChannel(ResolvedChannel $target): Channel
    {
        $channel = $this->findTargetChannel($target) ?? new CreateChannelAction(ChannelDto::from([
            'apps' => $this->app,
            'companies' => $this->company,
            'users' => $this->company->getAiAgentUserOrFail(),
            'entity_id' => $this->lead->people_id,
            'entity_namespace' => People::class,
            'name' => ucfirst($target->channelType) . ' People ' . $this->lead->people_id,
            'slug' => $this->targetChannelSlug($target),
        ]))->execute();

        return new HandConversationToPersonAction($channel, (int) $this->lead->people_id)
            ->execute($this->lead);
    }

    private function targetChannelSlug(ResolvedChannel $target): string
    {
        return SessionChannelService::createChannelSlug($target->channelType, (string) $target->contact->value);
    }

    private function dispatchOutbound(
        string $channelType,
        string $body,
        Contact $outboundContact,
        Message $message,
    ): bool {
        $twilioFrom = (string) $this->company->get(TwilioConfigurationEnum::TWILIO_PHONE_NUMBER->value);

        $providerResponse = null;

        try {
            $providerResponse = app(SendMessageToLeadAction::class, ['lead' => $this->lead])->execute(
                channel: $channelType,
                message: $body,
                from: $twilioFrom,
                title: $this->resolveEmailTitle(),
                to: (string) $outboundContact->value,
                fromAgent: $this->agent,
            );
            new LinkDeliveryMessageAction($message)->execute($providerResponse);
        } catch (Throwable $e) {
            // Keep the persisted attempt for auditing even when outbound delivery fails.
            report($e);
            $providerResponse ??= ['success' => false, 'error' => $e->getMessage()];
        }

        // A rejection the provider will not retry comes back as `success: false`, not as a throw.
        if (($providerResponse['success'] ?? true) === false) {
            $this->lead->emitLedgerEvent('lead.follow_up.send_failed', EventStatusEnum::ERROR, [
                'stage_id' => $this->lead->pipeline_stage_id,
                'channel' => $channelType,
                'message_id' => $message->getId(),
                'follow_up_count' => $this->lead->getFollowUpStateCount(),
                'by_agent_id' => $this->agent->getId(),
                'reason' => FollowUpFailureReasonEnum::SEND_FAILED->value,
                'error' => mb_substr((string) ($providerResponse['error'] ?? ''), 0, 500),
            ]);

            return false;
        }

        return true;
    }

    // A lead with no email thread yet (legacy, or never emailed) starts one under the company name.
    private function resolveEmailTitle(): string
    {
        return $this->lead->emailThreadReplySubject() ?? $this->company->name;
    }

    private function messageTypeVerbFor(string $channelType): string
    {
        return match ($channelType) {
            'whatsapp' => 'whatsapp',
            'email' => 'email',
            default => 'twilio-sms',
        };
    }

    private function advanceLeadStage(): bool
    {
        $before = $this->lead->pipeline_stage_id;
        $this->lead->moveToNextPipelineStage();

        return $this->lead->pipeline_stage_id !== $before;
    }

    private function skip(string $reason): FollowUpOutcome
    {
        $this->lead->emitLedgerEvent('lead.follow_up.skipped', payload: [
            'stage_id' => $this->lead->pipeline_stage_id,
            'reason' => $reason,
        ]);

        return FollowUpOutcome::skipped($reason);
    }

    /**
     * A plan that ran out of attempts moves nothing here (its touches already walked the stage), and
     * its state is reset by the end action so the stage config applies again; the ledger keeps the
     * exhaustion itself.
     */
    private function exhaustPlan(): FollowUpOutcome
    {
        $outcome = $this->exhaust('plan_max_attempts');
        new EndLeadFollowUpPlanAction($this->lead, ManualFollowUpPlan::REASON_EXHAUSTED)->execute();

        return $outcome;
    }

    private function exhaust(string $reason): FollowUpOutcome
    {
        $this->lead->markFollowUpExhausted($reason);
        $this->lead->emitLedgerEvent('lead.follow_up.exhausted', payload: [
            'stage_id' => $this->lead->pipeline_stage_id,
            'reason' => $reason,
        ]);

        return FollowUpOutcome::exhausted($reason);
    }

    /**
     * @param array{body: string, message: Message, channels: string[], all_succeeded: bool, any_succeeded: bool}|null $sent
     */
    private function completeTouch(
        ?array $sent,
        ResolvedChannel $primary,
        FollowUpConfig $config,
        ?string $templateName = null,
        ?string $metaTemplate = null,
        ?string $reason = null,
        bool $advanced = false,
    ): FollowUpOutcome {
        $this->lead->emitLedgerEvent('lead.follow_up.sent', payload: [
            'stage_id' => $this->lead->pipeline_stage_id,
            'channels' => $sent['channels'] ?? [$primary->channelType],
            // A touch that only moved the stage, or whose send was refused, is recorded as sent too:
            // these say which it was.
            'message_sent' => $sent['any_succeeded'] ?? false,
            'message_id' => $sent !== null ? $sent['message']->getId() : null,
            'all_channels_succeeded' => $sent['all_succeeded'] ?? null,
            'template' => $templateName,
            'meta_template' => $metaTemplate,
            'follow_up_count' => $this->lead->getFollowUpStateCount(),
            'by_agent_id' => $this->agent->getId(),
            'reason' => $reason,
            'advanced_stage' => $advanced,
            'channel_selection_strategy' => $config->channelSelection->value,
            'channel_selection_reason' => $primary->reason,
            'contact_id' => $primary->contact->getKey(),
            'source' => $config->plan !== null ? 'plan' : 'stage',
        ]);

        if ($sent !== null) {
            $this->fireAfterFollowUpWorkflow(
                $sent['message'],
                $sent['body'],
                $sent['channels'],
                $templateName,
                $advanced,
            );
        }

        return FollowUpOutcome::sent($sent['body'] ?? null);
    }
}
