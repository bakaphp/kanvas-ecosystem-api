<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Delivery;

use Illuminate\Database\Eloquent\Collection;
use Kanvas\Apps\Models\Apps;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Campaigns\Support\CampaignClaims;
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

    public function __construct(
        private readonly Campaign $campaign,
    ) {
        $this->app = $campaign->app;
        $this->resolver = new BatchRecipientResolverService();
        $this->channel = $campaign->channel;
        $this->manager = Users::getById($campaign->users_id, $this->app);
        $this->agent = $this->resolveSendingAgent();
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
                ->markedImportant((bool) $this->campaign->is_important)
                ->forCampaignRecipient($recipient);

            if ($this->campaign->template_name !== null) {
                $action->withEmailTemplate($this->campaign->template_name);
            }

            $sent = $action->execute(
                channel: $this->channel,
                message: $this->campaign->message,
                title: $this->campaign->subject,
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
            $this->recordOutboundMessage($lead, $to, $sent);

            new RecordLeadNoteAction($lead)->execute(
                $this->noteBody(),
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

            $sent = new SendEmailToPeopleAction($people)->execute(
                to: $to,
                message: $this->campaign->message,
                subject: $this->campaign->subject,
                attachmentUrls: CampaignRecipient::mergeAttachmentUrls(
                    $this->campaign->attachment_urls ?? [],
                    $recipient->attachment_urls ?? [],
                ),
                templateName: $this->campaign->template_name,
                important: (bool) $this->campaign->is_important,
                fromAgent: $this->agent,
                signatureOwner: $this->manager,
                campaignRecipient: $recipient,
                variables: $recipient->variables ?? [],
            );
            $this->markSent($recipient, $to);
            $this->recordOutboundMessage($people, $to, $sent);

            new RecordPeopleNoteAction($people)->execute(
                $this->noteBody(),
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

    private function noteBody(): string
    {
        return $this->campaign->subject !== null
            ? $this->campaign->subject . "\n\n" . $this->campaign->message
            : $this->campaign->message;
    }

    private function recordOutboundMessage(Lead|People $entity, string $to, array $providerResponse): void
    {
        try {
            new PersistOutboundMessageAction(
                entity: $entity,
                user: $this->manager,
                channelType: $this->channel,
                recipient: $to,
                content: $this->campaign->message,
                subject: $this->campaign->subject,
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
