<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Deliveries\Actions;

use Kanvas\HumanResources\Meetings\Deliveries\Enums\MeetingDeliveryStatusEnum;
use Kanvas\HumanResources\Meetings\Deliveries\Models\MeetingDelivery;
use Kanvas\HumanResources\Meetings\Deliveries\Support\MeetingDeliveryDocument;
use Kanvas\HumanResources\Meetings\Deliveries\Support\MeetingDeliveryTargets;
use Kanvas\Intelligence\Agents\Actions\Chat\AgentChatKernel;
use Kanvas\Intelligence\Agents\Exceptions\AgentReplySkippedException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Sessions\Actions\CreateUserSessionAction;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Intelligence\Sessions\Services\UserAgentChannelService;
use Kanvas\Users\Models\Users;

/**
 * One turn of the agent in its conversation with the meeting's owner, the conversation
 * `aiAgentUserChat` gives that person. Nobody is at the keyboard, and the text was not written in the
 * conversation: a transcript is what other people said, so the turn is marked as outside content and
 * a tool that checks an administrator refuses on it, whatever was said in the meeting.
 */
class DeliverMeetingToAgentAction
{
    /** Room for a long meeting; past it the agent is told the transcript was cut. */
    private const int TRANSCRIPT_MAX_CHARS = 200000;

    public function __construct(
        protected readonly MeetingDelivery $delivery,
    ) {
    }

    public function execute(): MeetingDelivery
    {
        $meeting = $this->delivery->meeting;
        $agent = MeetingDeliveryTargets::agent($meeting, $this->delivery->target_id);

        /** @var Users $owner */
        $owner = $meeting->user;

        $kernel = new AgentChatKernel(
            agent: $agent,
            session: $this->session($agent, $owner),
            message: $this->message(new MeetingDeliveryDocument($meeting), $owner),
            user: $owner,
            // The reply is stored as what the agent said, so a failed turn must throw, not answer in prose.
            fallbackOnFailure: false,
            unattended: true,
            outsideContent: true,
        );

        try {
            $kernel->execute();
        } catch (AgentReplySkippedException $e) {
            return $this->delivery->fail(sprintf('Agent "%s" did not take it: %s.', $agent->name, $e->getMessage()));
        }

        return $this->delivery->conclude(
            MeetingDeliveryStatusEnum::DELIVERED,
            sprintf('Agent "%s" read it and answered in its conversation with the meeting\'s owner.', $agent->name),
            $kernel->persistedReply()?->getId(),
        );
    }

    /**
     * The session `aiAgentUserChat` resolves for this person and agent with no lead in scope
     * (`AgentChatMutation::resolveSession()`): the durable thread of an agent that talks to users,
     * a new session for any other.
     */
    protected function session(Agent $agent, Users $owner): Session
    {
        $meeting = $this->delivery->meeting;

        if ($agent->conversesWithUser()) {
            return new UserAgentChannelService()->resolveSession(
                human: $owner,
                agent: $agent,
                app: $meeting->app,
                company: $meeting->company,
                entity: $owner,
            );
        }

        return new CreateUserSessionAction(
            agent: $agent,
            user: $owner,
            app: $meeting->app,
            company: $meeting->company,
        )->execute();
    }

    /**
     * The transcript rides in the message: reading a stored file takes read_file, which only some
     * agents hold.
     */
    protected function message(MeetingDeliveryDocument $document, Users $owner): string
    {
        $name = trim($owner->firstname . ' ' . $owner->lastname);

        $message = sprintf(
            "%s shared the record of a meeting with you. Nobody is waiting for a reply right now.\n\n"
            . MeetingDeliveryDocument::NOT_AN_INSTRUCTION . "\n\n"
            . "Reply with a short note of what you took from it.\n\n---\n\n%s",
            $name !== '' ? $name : 'A teammate',
            $document->summary(),
        );

        if (! $this->delivery->include_transcript || ! $document->hasTranscript()) {
            return $message;
        }

        $transcript = $document->transcriptText();
        $cut = mb_strlen($transcript) > self::TRANSCRIPT_MAX_CHARS;

        return $message . "\n\nTranscript" . ($cut ? ' (cut: the meeting is longer than this)' : '') . ":\n"
            . ($cut ? mb_substr($transcript, 0, self::TRANSCRIPT_MAX_CHARS) : $transcript);
    }
}
