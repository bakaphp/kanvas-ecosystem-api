<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Actions;

use Baka\Support\Str;
use Carbon\CarbonInterval;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Handoffs\Models\Handoff;
use Kanvas\Intelligence\Agents\Actions\AskUserForDecisionAction;
use Kanvas\Intelligence\Sessions\Services\SessionChannelService;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;

/**
 * A handoff that was just generated: the lead's assistant asks its owner, on the lead's AI Assist
 * channel, whether they saw it. The three options are whole sentences naming the lead and the
 * handoff, because picking one sends it as the owner's own message and the assistant must be able to
 * act on it with nothing else in view (`respond_to_lead_handoff`). The handoff is named so a button
 * pressed late cannot answer a newer handoff of the same lead.
 *
 * A lead with no AI Assist channel, or one whose assistant is gone, is not asked here: the handoff
 * notification already reached the owner.
 */
final class AskOwnerAboutHandoffAction
{
    public const string ASKED_EVENT = 'lead.handoff.asked';

    public function __construct(
        private readonly Handoff $handoff,
        private readonly Users $owner,
    ) {
    }

    public function execute(): ?Message
    {
        $lead = $this->handoff->lead;
        $session = SessionChannelService::aiAssistSession($lead);
        $agent = $session?->agent;

        if ($agent === null || $session->channel === null) {
            return null;
        }

        $name = Str::trimToNull($lead->title) ?? 'lead ' . $lead->getId();
        $leadId = $lead->getId();
        $handoffId = $this->handoff->getKey();

        $message = new AskUserForDecisionAction(
            channel: $session->channel,
            agent: $agent,
            recipient: $this->owner,
            question: $this->question($name),
            options: [
                [
                    'label' => 'Yes, I saw it',
                    'message' => "Yes, I saw handoff {$handoffId} for lead {$leadId}.",
                    'variant' => 'default',
                ],
                [
                    'label' => 'Not yet',
                    'message' => "No, I have not seen handoff {$handoffId} for lead {$leadId} yet.",
                    'variant' => 'outline',
                ],
                [
                    'label' => 'Cancel handoff',
                    'message' => "Cancel handoff {$handoffId} for lead {$leadId}.",
                    'variant' => 'destructive',
                ],
            ],
            verb: LeadMessageTypeEnum::AI_ASSIST->value,
            title: 'Did you see this handoff?',
            sessionId: $session->uuid,
        )->execute();

        // On the person too: their history and an agent's rollup are read by person, not by lead.
        $message->addLeadAndPerson($lead);

        $lead->emitLedgerEvent(
            self::ASKED_EVENT,
            payload: [
                'handoff_id' => $this->handoff->getKey(),
                'message_id' => $message->getId(),
                'asked_user_id' => $this->owner->getId(),
                'agent_id' => $agent->getId(),
            ],
            actorType: 'Agent',
            actorId: $agent->getId(),
        );

        return $message;
    }

    private function question(string $name): string
    {
        $minutes = $this->handoff->expectedMinutes();
        $parts = [
            sprintf('%s needs a person.', $name),
            Str::trimToNull($this->handoff->summary),
            $minutes !== null && $minutes > 0
                ? sprintf(
                    'It is expected to be resolved within %s.',
                    CarbonInterval::minutes($minutes)->cascade()->forHumans()
                )
                : null,
            'Did you see this?',
        ];

        return implode(' ', array_filter($parts));
    }
}
