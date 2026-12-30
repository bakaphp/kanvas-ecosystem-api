<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Delivery;

use Illuminate\Database\Eloquent\Collection;
use Kanvas\Apps\Models\Apps;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignDraft;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Campaigns\Support\CampaignClaims;
use Kanvas\Guild\Campaigns\Support\CampaignComposer;
use Kanvas\Guild\Campaigns\Support\CampaignHeartbeat;
use Kanvas\Guild\Customers\Actions\Communication\SendEmailToPeopleAction;
use Kanvas\Guild\Customers\Actions\RecordPeopleNoteAction;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Actions\Communication\SendMessageToLeadAction;
use Kanvas\Guild\Leads\Actions\RecordLeadNoteAction;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\BatchRecipientResolverService;
use Kanvas\Intelligence\Agents\Actions\Outreach\PersistOutboundMessageAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Users\Models\Users;
use Throwable;

final class LeadPeopleCampaignDelivery implements CampaignDelivery
{
    private readonly Apps $app;
    private readonly BatchRecipientResolverService $resolver;
    private readonly string $channel;
    private readonly Users $manager;
    private readonly ?Agent $agent;
    private readonly CampaignComposer $composer;

    public function __construct(
        private readonly Campaign $campaign,
    ) {
        $this->app = $campaign->app;
        $this->resolver = new BatchRecipientResolverService();
        $this->channel = $campaign->channel;
        $this->manager = Users::getById($campaign->users_id, $this->app);
        $this->agent = $this->resolveSendingAgent();
        $this->composer = new CampaignComposer(CampaignDraft::forSending($campaign, $this->manager, $this->agent));
    }

    public function deliver(Collection $claimed): int
    {
        $claimed->load(['lead', 'people']);
        $sent = 0;

        foreach ($claimed->values() as $position => $recipient) {
            CampaignHeartbeat::beat($this->campaign);

            if (CampaignClaims::settleIfStopped($this->campaign, $claimed->slice($position))) {
                break;
            }

            $status = $recipient->leads_id !== null
                ? $this->sendToLead($recipient)
                : $this->sendToPeople($recipient);

            if ($status === CampaignRecipientStatusEnum::SENT) {
                $sent++;
            }
        }

        return $sent;
    }

    private function sendToLead(CampaignRecipient $recipient): CampaignRecipientStatusEnum
    {
        $lead = $recipient->lead;

        if ($lead === null || (bool) $lead->get('do_not_contact')) {
            return $this->skip($recipient, 'do_not_contact');
        }

        $to = $this->resolver->deliverableContactValue($lead, $this->channel);
        if ($to === null) {
            return $this->skip($recipient, 'no_deliverable_contact');
        }

        try {
            if (! $recipient->markAttempted()) {
                return CampaignRecipientStatusEnum::SENDING;
            }

            $action = new SendMessageToLeadAction($lead)
                ->withSignatureOwner($this->manager)
                ->forCampaignRecipient($recipient);

            if ($this->channel === 'email') {
                $email = $this->composer->email($lead, slot: $recipient);
                $action->withComposedEmail($email);
            }
            $message = isset($email) ? $email->text : $this->composer->message($lead);
            // Before the send: a subject that cannot be filled in must not fail a text already gone.
            $subject = $this->composer->subject($lead);

            $sent = $action->execute(
                channel: $this->channel,
                message: $message,
                to: $to,
                fromAgent: $this->agent,
            );

            if (($sent['success'] ?? true) === false) {
                $recipient->destination = $to;
                $recipient->saveOrFail();
                $recipient->advanceToWhileClaimed(
                    CampaignRecipientStatusEnum::FAILED,
                    (string) ($sent['error'] ?? 'send_failed')
                );

                return CampaignRecipientStatusEnum::FAILED;
            }

            $this->markSent($recipient, $to);
            $this->recordOutboundMessage($lead, $to, $message, $subject, $sent);

            new RecordLeadNoteAction($lead)->execute(
                $this->noteBody($message, $subject),
                'campaign',
                $this->manager,
                false,
            );

            return CampaignRecipientStatusEnum::SENT;
        } catch (Throwable $e) {
            return $this->fail($recipient, $e);
        }
    }

    private function sendToPeople(CampaignRecipient $recipient): CampaignRecipientStatusEnum
    {
        $people = $recipient->people;

        if ($people === null || (bool) $people->get('do_not_contact')) {
            return $this->skip($recipient, 'do_not_contact');
        }

        $to = $this->resolver->deliverableContactValueForPeople($people, $this->channel);
        if ($to === null) {
            return $this->skip($recipient, 'no_deliverable_contact');
        }

        try {
            if (! $recipient->markAttempted()) {
                return CampaignRecipientStatusEnum::SENDING;
            }

            $variables = $recipient->variables ?? [];
            $email = $this->composer->email(
                $people,
                $variables,
                $recipient->attachment_urls ?? [],
                $recipient,
            );
            $subject = $this->composer->subject($people, $variables);
            $sent = new SendEmailToPeopleAction($people)->sendComposed(
                to: $to,
                content: $email,
                fromAgent: $this->agent,
                signatureOwner: $this->manager,
            );
            $this->markSent($recipient, $to);
            $this->recordOutboundMessage($people, $to, $email->text, $subject, $sent);

            new RecordPeopleNoteAction($people)->execute(
                $this->noteBody($email->text, $subject),
                'campaign',
                $this->manager,
                false,
            );

            return CampaignRecipientStatusEnum::SENT;
        } catch (Throwable $e) {
            return $this->fail($recipient, $e);
        }
    }

    private function markSent(CampaignRecipient $recipient, string $to): void
    {
        $recipient->destination = $to;
        $recipient->saveOrFail();
        $recipient->advanceTo(CampaignRecipientStatusEnum::SENT);
    }

    private function skip(CampaignRecipient $recipient, string $reason): CampaignRecipientStatusEnum
    {
        $recipient->advanceToWhileClaimed(CampaignRecipientStatusEnum::SKIPPED, $reason);

        return CampaignRecipientStatusEnum::SKIPPED;
    }

    private function fail(CampaignRecipient $recipient, Throwable $e): CampaignRecipientStatusEnum
    {
        report($e);
        $recipient->advanceToWhileClaimed(CampaignRecipientStatusEnum::FAILED, substr($e->getMessage(), 0, 64));

        return CampaignRecipientStatusEnum::FAILED;
    }

    private function noteBody(string $message, ?string $subject): string
    {
        return $subject !== null ? $subject . "\n\n" . $message : $message;
    }

    private function recordOutboundMessage(
        Lead|People $entity,
        string $to,
        string $message,
        ?string $subject,
        array $providerResponse
    ): void {
        try {
            new PersistOutboundMessageAction(
                entity: $entity,
                user: $this->manager,
                channelType: $this->channel,
                recipient: $to,
                content: $message,
                subject: $subject,
                fromAi: false,
                tag: 'campaign',
            )->execute($providerResponse);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function resolveSendingAgent(): ?Agent
    {
        $agentId = $this->campaign->criteria['agents_id'] ?? null;

        if ($agentId === null) {
            return null;
        }

        try {
            return Agent::getById((int) $agentId, $this->app);
        } catch (ModelNotFoundException) {
            return null;
        }
    }
}
