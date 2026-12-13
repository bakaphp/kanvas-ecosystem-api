<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\FollowUp\Actions;

use Illuminate\Support\Carbon;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Actions\AskUserForDecisionAction;
use Kanvas\Intelligence\FollowUp\DataTransferObject\ManualFollowUpPlan;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Intelligence\Sessions\Services\SessionChannelService;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;

/**
 * A plan that sent all its messages: the lead's assistant asks the person who set it, on the lead's
 * AI Assist channel, whether the regular follow-up takes over. The two options are whole sentences
 * naming the lead, because picking one sends it as that person's own message and the assistant must
 * be able to act on it with nothing else in view (`set_lead_follow_up_enabled`).
 *
 * A lead with no AI Assist channel, or one whose assistant is gone, is not asked here: the caller's
 * notification still tells the person.
 */
final class AskStageFollowUpApprovalAction
{
    public function __construct(
        private readonly Lead $lead,
        private readonly ManualFollowUpPlan $plan,
        private readonly Users $setter,
    ) {
    }

    public function execute(): ?Message
    {
        $channel = Channel::query()
            ->fromApp($this->lead->app)
            ->fromCompany($this->lead->company)
            ->notDeleted()
            ->where('slug', SessionChannelService::createChannelSlug('ai-assist', (string) $this->lead->getId()))
            ->first();

        $session = $channel === null ? null : Session::query()
            ->where('channel_id', $channel->getId())
            ->orderByDesc('id')
            ->first();
        $agent = $session?->agent;

        if ($channel === null || $agent === null) {
            return null;
        }

        // The question is rendered as markdown, which lets raw HTML through.
        $name = e(trim((string) $this->lead->title) ?: 'lead ' . $this->lead->getId());
        $leadId = $this->lead->getId();

        $message = new AskUserForDecisionAction(
            channel: $channel,
            agent: $agent,
            recipient: $this->setter,
            question: sprintf(
                'Your follow-up plan for %s sent its %d %s message(s) with no reply, so I switched follow-up off '
                . 'for this lead. Should the regular follow-up continue from here? Until you answer, nothing more is sent.',
                $name,
                (int) $this->plan->attemptsSent,
                $this->plan->channel,
            ),
            options: [
                [
                    'label' => 'Continue regular follow-up',
                    'message' => "Yes, continue the regular follow-up for lead {$leadId}.",
                    'variant' => 'default',
                ],
                [
                    'label' => 'Keep follow-up off',
                    'message' => "No, keep follow-up off for lead {$leadId}.",
                    'variant' => 'outline',
                ],
            ],
            verb: LeadMessageTypeEnum::AI_ASSIST->value,
            title: 'Continue the regular follow-up?',
            sessionId: $session->uuid,
        )->execute();

        // On the person too: their history and an agent's rollup are read by person, not by lead.
        $message->addLeadAndPerson($this->lead);

        $this->lead->setLastFollowUpPlan($this->plan->withApprovalAsked(Carbon::now(), $message->getId()));

        return $message;
    }
}
