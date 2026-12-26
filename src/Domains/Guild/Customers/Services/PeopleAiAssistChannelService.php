<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Intelligence\Agents\Actions\CreateAIAssistChannelAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Intelligence\Sessions\Services\SessionChannelService;
use Kanvas\Social\Channels\Enums\ChannelNameEnum;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Enums\MessageSenderTypeEnum;
use Kanvas\Social\Messages\Models\Message;

/**
 * The person's AI Assist channel ("ai-assist-people-{id}"): what the team and the assistant said
 * about them on it, plus a copy of everything said on the AI Assist channel of each of their leads.
 */
class PeopleAiAssistChannelService
{
    /** Holds back a second opening of the same person until the first one has its session. */
    public const string OPENING_LOCK = 'people-ai-assist-opening:';

    public function findForPeople(People $people): ?Channel
    {
        return Channel::query()
            ->fromApp($people->app)
            ->fromCompany($people->company)
            ->where('slug', SessionChannelService::aiAssistSlug($people))
            // A message sent to this slug with no record named opens a channel of its own under it.
            ->where('entity_id', (string) $people->getId())
            ->notDeleted()
            ->first();
    }

    /**
     * The session the team asks about this person on. Null when AI Assist is off, nobody opened one,
     * or its agent is deactivated.
     */
    public function answeringSession(People $people): ?Session
    {
        if (! CreateAIAssistChannelAction::isEnabled($people, $people->app)) {
            return null;
        }

        $channel = $this->findForPeople($people);
        $session = $channel !== null ? Session::query()->answeringOn($channel)->first() : null;

        return $session?->agent?->is_active ? $session : null;
    }

    /**
     * The same session, opened when it is missing with the agent CreatePeopleSocialChannelsAction
     * would give it. Only the AI Assist channel: nothing a customer is written to on.
     */
    public function open(People $people): ?Session
    {
        return $this->answeringSession($people) ?? Cache::lock(self::OPENING_LOCK . $people->getId(), 30)->block(
            10,
            function () use ($people): ?Session {
                $session = $this->answeringSession($people);

                if ($session !== null) {
                    return $session;
                }

                $agentId = LeadsRepository::getPeopleCurrentLead($people)?->conversationAgentId()
                    ?? Agent::query()->conversationDefaultOf($people->app, $people->company)->value('id');

                $opening = CreateAIAssistChannelAction::ifEnabled(
                    $people,
                    $people->app,
                    [],
                    (int) $agentId
                );

                if ($opening === null || ! $opening->hasActiveAgent()) {
                    return null;
                }

                $opening->execute();

                return $this->answeringSession($people);
            }
        );
    }

    /**
     * The first message of the person's channel, when it is the greeting: the assistant's own, with
     * the greeting's text. A channel opened while no greeting was set starts with somebody's question.
     */
    public function greetingOf(People $people, string $greeting): ?Message
    {
        $first = $this->findForPeople($people)
            ?->messages()
            ->oldest('messages.id')
            ->first();

        if ($first === null || $first->contentText() !== $greeting) {
            return null;
        }

        return MessageSenderTypeEnum::fromPayload($first->getMessage()) === MessageSenderTypeEnum::AGENT
            ? $first
            : null;
    }

    /**
     * What the AI Assist channels of the person's leads already hold, for a person's channel opened
     * after those conversations started. Only what is missing is attached, so it is safe to repeat.
     */
    public function copyLeadsHistory(People $people, Channel $personChannel): void
    {
        // As text, like the column: numbers would keep the entity index from being used.
        $leadIds = LeadsRepository::getPeopleLeads($people)
            ->pluck('id')
            ->map(fn ($id): string => (string) $id);

        if ($leadIds->isEmpty()) {
            return;
        }

        $leadChannelIds = Channel::query()
            ->where('apps_id', $personChannel->apps_id)
            ->where('companies_id', $personChannel->companies_id)
            ->where('entity_namespace', Lead::class)
            ->whereIn('entity_id', $leadIds->all())
            ->where('name', ChannelNameEnum::AI_ASSIST->value)
            ->notDeleted()
            ->pluck('id');

        if ($leadChannelIds->isEmpty()) {
            return;
        }

        $pivot = $personChannel->messages()->getTable();
        $messages = new Message()->getTable();
        $connection = DB::connection($personChannel->getConnectionName());

        // Joined to the messages: a deleted one keeps its row here, and copied it would become a
        // last message the channel cannot show.
        $missing = $connection->table($pivot)
            ->join($messages, $messages . '.id', '=', $pivot . '.messages_id')
            ->where($messages . '.is_deleted', 0)
            ->whereIn($pivot . '.channel_id', $leadChannelIds)
            ->whereNotIn(
                $pivot . '.messages_id',
                $connection->table($pivot)
                    ->select('messages_id')
                    ->where('channel_id', $personChannel->getId())
            )
            ->pluck($pivot . '.users_id', $pivot . '.messages_id');

        if ($missing->isEmpty()) {
            return;
        }

        $attachedAt = Channel::attachedAfterTheOriginal();

        $personChannel->messages()->attach(
            $missing->map(fn ($usersId): array => [
                'users_id' => (int) $usersId,
                'created_at' => $attachedAt,
                'updated_at' => $attachedAt,
            ])->all()
        );

        $personChannel->advanceLastMessage((int) $missing->keys()->max());
    }
}
