<?php

declare(strict_types=1);

namespace App\Console\Commands\Intelligence\Messaging;

use Baka\Support\Str;
use Baka\Traits\KanvasJobsTrait;
use Exception;
use GuzzleHttp\Exception\ClientException;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Messages\Actions\LinkDeliveryMessageAction;
use Kanvas\Companies\Enums\ConfigurationEnum as CompanyConfigurationEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\DealerSocket\Enums\CustomFieldEnum as DealerSocketCustomFieldEnum;
use Kanvas\Connectors\DealerSocket\Services\DealerSocketWorkNoteService;
use Kanvas\Connectors\DriveCentric\Actions\AddCommentToDealAction;
use Kanvas\Connectors\DriveCentric\Enums\ConfigurationEnum as DriveCentricConfigurationEnum;
use Kanvas\Connectors\Elead\Entities\Lead as EntitiesLead;
use Kanvas\Connectors\Elead\Entities\SalesActivities;
use Kanvas\Connectors\Elead\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Actions\PushNoteToLeadAction;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum as EnumsCustomFieldEnum;
use Kanvas\Connectors\VoiceBridge\Jobs\LeadVoiceFollowUpJob;
use Kanvas\Event\Events\Services\ResourceAppointmentService;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Actions\Communication\SendMessageToLeadAction;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadsEnumsConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Leads\Enums\AgentReachOutConfigEnum;
use Kanvas\Services\DailyReportService;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Throwable;

class SendDelayMessageCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:intelligence:send-delay-message {app_id}';

    public function handle(): void
    {
        $app = Apps::getById((int) $this->argument('app_id'));
        $this->overwriteAppService($app);

        $companies = Companies::getByCustomFieldBuilder(
            CompanyConfigurationEnum::MESSAGE_MINUTES_INTERVAL->value,
            null
        )->get()->keyBy('id');

        // Agent Reach Out uses 60 minutes as its fallback. Include companies
        // with pending delayed drafts even when they have no explicit legacy
        // delay setting, without changing how legacy first messages are found.
        // A company that is here only for a held first message gets nothing else sent.
        $onlyHeldFirstMessages = [];
        foreach (['agent-reach-out-delayed', AgentReachOutConfigEnum::HELD_FIRST_MESSAGE_TAG] as $tag) {
            foreach ($this->companyIdsHolding($app, $tag)->diff($companies->keys()) as $companyId) {
                $companies->put($companyId, Companies::getById((int) $companyId));
                $onlyHeldFirstMessages[$companyId] = $tag === AgentReachOutConfigEnum::HELD_FIRST_MESSAGE_TAG;
            }
        }

        foreach ($companies as $company) {
            $this->newLine();
            $this->info('Processing company: ' . $company->name);

            $delayMinutes = $company->get(CompanyConfigurationEnum::MESSAGE_MINUTES_INTERVAL->value)
                ?? CompanyConfigurationEnum::MESSAGE_MINUTES_INTERVAL_DEFAULT;
            $messages = $this->getLockedFirstMessages($app, $company, $delayMinutes);

            foreach ($messages as $message) {
                if (($onlyHeldFirstMessages[$company->getId()] ?? false)
                    && ! $message->hasTag([AgentReachOutConfigEnum::HELD_FIRST_MESSAGE_TAG])
                ) {
                    continue;
                }

                $this->processMessage($company, $message, $delayMinutes);
            }

            $this->info('Processed messages for company: ' . $company->name);
        }
    }

    /**
     * @return Collection<int, int>
     */
    private function companyIdsHolding(Apps $app, string $tag): Collection
    {
        return Message::fromApp($app)
            ->where('is_locked', 1)
            ->whereHas('tags', fn ($query) => $query->where('name', $tag))
            ->distinct()
            ->pluck('companies_id');
    }

    protected function getLockedFirstMessages(Apps $app, Companies $company, int $delayMinutes): iterable
    {
        return Message::fromApp($app)
            ->fromCompany($company)
            ->where('is_locked', 1)
            ->whereHas(
                'messageType',
                fn ($query) => $query->whereIn('verb', [
                    'mailgun-email',
                    'twilio-sms',
                    'whatsapp-contact',
                    'whatsapp',
                    'whatsapp-text',
                    'whatsapp-image',
                ])
            )
            // Include messages from the previous day so a delay can cross
            // midnight, while avoiding an unbounded scan of abandoned drafts.
            ->where('created_at', '>=', now()->subMinutes($delayMinutes)->subDay())
            ->where('created_at', '<=', now()->subMinutes($delayMinutes))
            ->cursor();
    }

    protected function processMessage(Companies $company, Message $message, int $delayMinutes): void
    {
        try {
            $lead = $message->preferredEntity(Lead::class);
        } catch (Throwable $e) {
            report($e);
            $this->error('Message ID ' . $message->getId() . ' has an invalid Lead entity. Skipping.');
            $message->setUnlock();

            return;
        }

        if ($lead instanceof People) {
            $lead = $lead->leads()->isOpen($lead->company)->first();
        }

        if (! $lead instanceof Lead) {
            $this->info('Message ID ' . $message->getId() . ' is not linked to an open Lead entity. Skipping.');
            $message->setUnlock();

            return;
        }

        $isAgentReachOut = $message->hasTag(['agent-reach-out']);
        $isDelayedAgentReachOut = $message->hasTag(['agent-reach-out-delayed']);
        $isLegacyFirstMessage = $message->hasTag(['first-message']) && ! $isAgentReachOut;

        if (! $isLegacyFirstMessage && ! $isDelayedAgentReachOut) {
            $this->info('Message ID ' . $message->getId() . ' does not have "first-message" tag. Skipping.');
            // A new reach-out may be locked for human approval rather than delay.
            // Leave that lock untouched; the approval workflow owns it.
            if (! $isAgentReachOut) {
                $message->setUnlock();
            }

            return;
        }

        $this->info('Processing lead name ' . $lead->people->name . ' for message ID ' . $message->getId());

        if ($lead->isAiMuted()) {
            $message->setUnlock();
            $lead->set(AgentReachOutConfigEnum::STATUS->value, AgentReachOutConfigEnum::STATUS_MUTED);
            $this->error('AI Mode OFF for Lead ID ' . $lead->getId());

            return;
        }

        if ($this->hasBeenContactedBySalesAgent($lead, $company)) {
            $crmIdMissing = ! $lead->hasBeenContacted() && $this->isMissingOpportunityId($lead, $company);
            $this->drop(
                $message,
                $lead,
                $crmIdMissing ? 'crm_id_missing' : 'contacted_by_salesperson_before_delay'
            );
            $this->info('Lead ID ' . $lead->getId() . ($crmIdMissing
                ? ' cannot be checked in the CRM. Skipping.'
                : ' has already been contacted by sales agent. Skipping.'));

            return;
        }

        $reasonNotToSend = $message->hasTag(['first-message']) ? $this->reasonNotToSend($lead, $company) : null;
        if ($reasonNotToSend !== null) {
            $this->drop($message, $lead, $reasonNotToSend);
            $this->info('Lead ID ' . $lead->getId() . ' no longer needs a first message: ' . $reasonNotToSend);

            return;
        }

        // FIRST_MESSAGE holds one text for the whole lead: with a text and an email held, the last one's.
        $messageContent = $isDelayedAgentReachOut || $this->isHeldForARep($lead)
            ? (string) ($message->message['content'] ?? '')
            : (string) ($lead->get(LeadsEnumsConfigurationEnum::FIRST_MESSAGE->value) ?? '');
        if (empty($messageContent)) {
            $this->info('Lead ID ' . $lead->getId() . ' does not have a first message configured. Skipping.');
            $message->setUnlock();

            return;
        }

        if (! $this->sendCrmDelayNote($lead, $message, $company, $delayMinutes)) {
            return;
        }

        $this->sendDelayedMessage($lead, $message, $messageContent);
    }

    private function drop(Message $message, Lead $lead, string $reason): void
    {
        $message->setUnlock();
        $lead->set(AgentReachOutConfigEnum::STATUS->value, AgentReachOutConfigEnum::STATUS_SKIPPED);
        $lead->set(AgentReachOutConfigEnum::REASON->value, $reason);
    }

    /**
     * What happened on the lead while its first message was held. The text and the email of one first
     * message are held apart: the one that left first does not stop the other, and neither does the
     * CRM, which says contacted because of it.
     */
    private function reasonNotToSend(Lead $lead, Companies $company): ?string
    {
        $answer = (array) $lead->get(LeadsEnumsConfigurationEnum::FIRST_ANSWER->value);

        $answeredWith = $answer !== [] ? Message::query()->find((int) ($answer['message_id'] ?? 0)) : null;
        $isOurFirstMessage = $answeredWith?->hasTag(['first-message']) ?? false;

        return match (true) {
            ! $isOurFirstMessage && ($answer !== [] || $lead->isConnectedOnCrm()) => 'answered_before_delay',
            ResourceAppointmentService::upcoming($lead, $company->getTimezoneOrUtc())->isNotEmpty()
                => 'appointment_booked_before_delay',
            default => null,
        };
    }

    protected function hasBeenContactedBySalesAgent(Lead $lead, Companies $company): bool
    {
        $hasBeenContacted = $lead->hasBeenContacted();

        if (! $this->isElead($company)) {
            return $hasBeenContacted;
        }

        if ($this->isMissingOpportunityId($lead, $company)) {
            $this->info('Lead ID ' . $lead->getId() . ' does not have an Opportunity ID. Skipping.');

            return true;
        }

        try {
            return SalesActivities::hasSalesAgentReachedOut(
                $lead->app,
                $lead->company,
                $lead->get(CustomFieldEnum::OPPORTUNITY_ID->value)
            ) || $hasBeenContacted;
        } catch (Exception $e) {
            $this->error('Error checking sales activity for Lead ID ' . $lead->getId() . ': ' . $e->getMessage());

            return $hasBeenContacted;
        }
    }

    private function isElead(Companies $company): bool
    {
        return $company->get(CustomFieldEnum::COMPANY->value) !== null;
    }

    private function isMissingOpportunityId(Lead $lead, Companies $company): bool
    {
        return $this->isElead($company) && empty($lead->get(CustomFieldEnum::OPPORTUNITY_ID->value));
    }

    protected function sendCrmDelayNote(
        Lead $lead,
        Message $message,
        Companies $company,
        int $delayMinutes
    ): bool {
        if ($lead->get('delay_message_sent')) {
            return true;
        }

        $crmIntegration = $this->resolveCrmIntegration($company);
        $note = 'Sally sent the first message after the lead had been open for '
            . $delayMinutes . ' minutes with no contact from a sales agent.';

        try {
            $this->addDelayNoteToCrm($lead, $message, $crmIntegration, $note);
            $lead->set('delay_message_sent', true);

            return true;
        } catch (ClientException $e) {
            if (Str::contains($e->getMessage(), 'not active')
                || Str::contains($e->getMessage(), 'InactiveOpportunity')) {
                $lead->close();
                $this->info('Lead ID ' . $lead->getId() . ' opportunity is inactive. Closing lead.');
            } else {
                $this->error('Error adding CRM note for Lead ID ' . $lead->getId() . ': ' . $e->getMessage());
            }

            return false;
        } catch (Exception $e) {
            $this->error('Error adding CRM note for Lead ID ' . $lead->getId() . ': ' . $e->getMessage());

            return false;
        }
    }

    protected function sendDelayedMessage(Lead $lead, Message $message, string $messageContent): void
    {
        $communicationChannel = $message->get('communicationChannel');
        $fromNumber = $message->get('from_number');
        $title = $message->get('title');

        try {
            $action = new SendMessageToLeadAction($lead);
            if ($message->hasTag(['agent-reach-out-delayed'])) {
                $action->withEmailTemplate(AgentReachOutConfigEnum::EMAIL_TEMPLATE);
            }

            $providerResponse = $action->execute(
                $communicationChannel,
                $messageContent,
                $fromNumber,
                $title,
                fromAgent: $this->agentHeldFor($lead, $message),
            );
            new LinkDeliveryMessageAction($message)->execute($providerResponse);

            $message->setUnlock();
            $message->setPublic();
            $message->created_at = date('Y-m-d H:i:s');
            $message->saveOrFail();

            $lead->set(LeadsEnumsConfigurationEnum::SENT_FIRST_MESSAGE_AT->value, $message->created_at);
            if ($message->hasTag(['agent-reach-out-delayed'])) {
                $channelsSent = (array) $lead->get(AgentReachOutConfigEnum::CHANNELS_SENT->value);
                $channelsSent[] = $communicationChannel;
                $lead->set(
                    AgentReachOutConfigEnum::CHANNELS_SENT->value,
                    array_values(array_unique(array_filter($channelsSent))),
                );
                $lead->set(AgentReachOutConfigEnum::SENT_AT->value, $message->created_at);
                $lead->set(AgentReachOutConfigEnum::STATUS->value, AgentReachOutConfigEnum::STATUS_SENT);
            }

            $message->fireWorkflow(
                WorkflowEnum::CREATED->value,
                true,
                ['app' => $message->app]
            );
            // A refused send (no address, opted out) is reported in the response, not thrown.
            if (($providerResponse['success'] ?? true) !== false) {
                $message->announceOnChannels();
                $this->scheduleVoiceFollowUp($lead, $message);
            }

            $this->info('Sent delayed message for Lead ID ' . $lead->getId() . ' for message ID ' . $message->getId());

            DailyReportService::track($lead->app, $lead->company, 'ai_delayed_message_sent');
        } catch (Exception $e) {
            $this->error('Error sending message for Lead ID ' . $lead->getId() . ': ' . $e->getMessage());
        }
    }

    private function isHeldForARep(Lead $lead): bool
    {
        return (bool) $lead->get(LeadsEnumsConfigurationEnum::HOLD_FIRST_MESSAGE->value);
    }

    /**
     * Sent at once, this message leaves as its agent, from the agent's own mailbox; the wait does not
     * change who wrote it. Any other delayed message leaves as the company.
     */
    private function agentHeldFor(Lead $lead, Message $message): ?Agent
    {
        if (! $this->isHeldForARep($lead)) {
            return null;
        }

        return Agent::query()
            ->fromApp($lead->app)
            ->notDeleted()
            ->find((int) ($message->message['agent_id'] ?? $message->get('agent_id')));
    }

    private function scheduleVoiceFollowUp(Lead $lead, Message $message): void
    {
        $minutes = (int) $message->get(AgentReachOutConfigEnum::VOICE_FOLLOW_UP_MINUTES);

        if ($minutes > 0) {
            LeadVoiceFollowUpJob::dispatch($lead)->delay(now()->addMinutes($minutes));
        }
    }

    protected function resolveCrmIntegration(Companies $company): ?IntegrationsEnum
    {
        if ($company->get(CustomFieldEnum::COMPANY->value) !== null) {
            return IntegrationsEnum::ELEAD;
        }

        if ($company->get(EnumsCustomFieldEnum::COMPANY->value) !== null) {
            return IntegrationsEnum::VIN_SOLUTION;
        }

        if ($company->get(DealerSocketCustomFieldEnum::DEALER_SOCKET_CREDENTIAL->value) !== null) {
            return IntegrationsEnum::DEALERSOCKET;
        }

        if ($company->get(DriveCentricConfigurationEnum::STORE_ID->value) !== null) {
            return IntegrationsEnum::DRIVE_CENTRIC;
        }

        return null;
    }

    protected function addDelayNoteToCrm(
        Lead $lead,
        Message $message,
        ?IntegrationsEnum $crmIntegration,
        string $note
    ): mixed {
        return match ($crmIntegration) {
            IntegrationsEnum::ELEAD => tap(
                EntitiesLead::getById(
                    $lead->app,
                    $lead->company,
                    (string) $lead->get(CustomFieldEnum::OPPORTUNITY_ID->value)
                ),
                fn (EntitiesLead $eLeadOpportunity) => $eLeadOpportunity->addComment($note)
            ),
            IntegrationsEnum::VIN_SOLUTION => new PushNoteToLeadAction(
                lead: $lead,
                message: $message,
            )->execute($note),
            IntegrationsEnum::DEALERSOCKET => new DealerSocketWorkNoteService(
                $lead->app,
                $lead->company
            )->addSimpleNote($lead, $note),
            IntegrationsEnum::DRIVE_CENTRIC => new AddCommentToDealAction($lead)->execute($note),
            default => null,
        };
    }
}
