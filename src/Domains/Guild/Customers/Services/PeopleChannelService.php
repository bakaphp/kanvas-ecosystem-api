<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Services;

use DateTimeInterface;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Social\Channels\Actions\CreateChannelAction;
use Kanvas\Social\Channels\DataTransferObject\Channel as ChannelDto;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;

/**
 * Durable conversation channel keyed by People. Each People row has one stable
 * channel ("people-channel-{id}") that accumulates every conversation the agent
 * ever has with that prospect across every Lead they generate.
 */
class PeopleChannelService
{
    public const string SLUG_PREFIX = 'people-channel-';

    public function findOrCreateForPeople(
        People $people,
        Apps $app,
        Companies $company,
        ?Users $user = null,
    ): Channel {
        $owner = $this->resolveOwnerUser($people, $company, $user);

        $dto = new ChannelDto(
            apps: $app,
            companies: $company,
            users: $owner,
            entity_id: $people->getId(),
            entity_namespace: People::class,
            name: 'Conversation with ' . trim((string) $people->getName()),
            description: 'Durable people-scoped conversation channel.',
            slug: $this->slugFor($people),
        );

        return new CreateChannelAction($dto)->execute();
    }

    public function findForPeople(People $people): ?Channel
    {
        return $people->socialChannels()
            ->where('slug', $this->slugFor($people))
            ->oldest('id')
            ->first();
    }

    public function attachMessageToPeopleChannel(
        Message $message,
        People $people,
        Apps $app,
        Companies $company,
        ?Users $user = null,
    ): void {
        $this->placeOnChannel($message, $people, $app, $company, $user);

        $message->addEntity($people);
    }

    /**
     * On the person's channel and nothing else: the message gets no link to the person, so a message
     * that is about something else (a lead's timeline event, shared by every person on the lead)
     * keeps the one link it was given.
     *
     * @return bool false when the message was on the channel already
     */
    public function placeOnPersonChannel(
        Message $message,
        People $people,
        ?DateTimeInterface $attachedAt = null
    ): bool {
        return $this->placeOnChannel(
            $message,
            $people,
            $message->app,
            $message->company,
            attachedAt: $attachedAt
        );
    }

    private function placeOnChannel(
        Message $message,
        People $people,
        Apps $app,
        Companies $company,
        ?Users $user = null,
        ?DateTimeInterface $attachedAt = null,
    ): bool {
        $channel = $this->findOrCreateForPeople($people, $app, $company, $user);
        $owner = $this->resolveOwnerUser($people, $company, $user);

        return $channel->attachMessage(
            $message,
            (int) ($message->users_id ?? $owner->getId()),
            $attachedAt
        );
    }

    /**
     * A message of the person's customer conversation, on their channel: the whole conversation
     * across every lead they ever had. The tenant is the message's: it is filed already, and a
     * person imported before apps existed carries none of their own.
     */
    public function recordOnPerson(Message $message, People $people, ?Users $user = null): void
    {
        $this->attachMessageToPeopleChannel(
            $message,
            $people,
            $message->app,
            $message->company,
            $user
        );
    }

    public function slugFor(People $people): string
    {
        return self::SLUG_PREFIX . $people->getId();
    }

    /**
     * Caller-supplied user → AI agent user → People creator. No auth() —
     * runs in queued/background contexts where no request is in scope.
     */
    private function resolveOwnerUser(People $people, Companies $company, ?Users $user): Users
    {
        if ($user !== null) {
            return $user;
        }

        $aiAgentUser = $company->getAiAgentUser();
        if ($aiAgentUser !== null) {
            return $aiAgentUser;
        }

        $creator = $people->user;
        if ($creator instanceof Users) {
            return $creator;
        }

        throw new ValidationException(
            'Cannot create or attach to a People channel: no user passed in, '
            . 'no AI agent user configured for company ' . $company->getId()
            . ', and People row ' . $people->getId() . ' has no creator.'
        );
    }
}
