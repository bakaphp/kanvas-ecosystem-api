<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Services;

use Illuminate\Support\Facades\DB;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Intelligence\Sessions\Services\SessionChannelService;
use Kanvas\Social\Channels\Enums\ChannelNameEnum;
use Kanvas\Social\Channels\Events\ChannelMessageCreatedEvent;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;

/**
 * The person's AI Assist channel ("ai-assist-people-{id}"): what the team and the assistant said
 * about them on it, plus everything said on the AI Assist channel of each of their leads.
 */
class PeopleAiAssistChannelService
{
    /**
     * A lead's is "ai-assist-{lead id}", so the person's cannot be "ai-assist-{people id}".
     */
    public function slugFor(People $people): string
    {
        return SessionChannelService::createChannelSlug('ai-assist', 'people-' . $people->getId());
    }

    public function find(People $people): ?Channel
    {
        return Channel::query()
            ->fromApp($people->app)
            ->fromCompany($people->company)
            ->where('slug', $this->slugFor($people))
            ->notDeleted()
            ->first();
    }

    /**
     * A copy of a message written on a lead's AI Assist channel. Attached by hand, not with
     * Channel::addMessage(): that fires the channel's `updated` rule, and the assistant would answer
     * the same question a second time, on the person's channel.
     */
    public function mirror(Message $message, Channel $personChannel): void
    {
        $alreadyThere = $personChannel->messages()
            ->where('messages.id', $message->getId())
            ->exists();

        if (! $alreadyThere) {
            $personChannel->messages()->attach($message->getId(), [
                'users_id' => $message->users_id,
                ...$this->copiedAt(),
            ]);
        }

        // Also when the copy was already there: a copy cut short before this is finished here.
        $this->moveLastMessageForward($personChannel, (int) $message->getId());

        if ($alreadyThere) {
            return;
        }

        // Whoever has the person's channel open sees it arrive, the same as on the lead's.
        if ($message->isBroadcastable()) {
            ChannelMessageCreatedEvent::dispatch($personChannel, $message);
        }
    }

    /**
     * What was already said on the AI Assist channel of every lead the person has, for a person's
     * channel opened after those conversations started.
     */
    public function copyLeadsHistory(People $people, Channel $personChannel): void
    {
        $leadIds = LeadsRepository::getPeopleLeadsWithHistory($people)->pluck('id');

        if ($leadIds->isEmpty()) {
            return;
        }

        $leadChannelIds = Channel::query()
            ->where('apps_id', $personChannel->apps_id)
            ->where('companies_id', $personChannel->companies_id)
            ->where('entity_namespace', Lead::class)
            // As text, like the column: numbers would keep the entity index from being used.
            ->whereIn('entity_id', $leadIds->map(fn ($id): string => (string) $id)->all())
            ->where('name', ChannelNameEnum::AI_ASSIST->value)
            ->notDeleted()
            ->pluck('id');

        if ($leadChannelIds->isEmpty()) {
            return;
        }

        $pivot = $personChannel->messages()->getTable();
        $connection = DB::connection($personChannel->getConnectionName());

        $rows = $connection->table($pivot)
            ->whereIn('channel_id', $leadChannelIds)
            ->whereNotIn('messages_id', $connection->table($pivot)
                ->select('messages_id')
                ->where('channel_id', $personChannel->getId()))
            ->orderBy('messages_id')
            ->get(['messages_id', 'users_id'])
            ->unique('messages_id');

        if ($rows->isEmpty()) {
            return;
        }

        $copiedAt = $this->copiedAt();

        $personChannel->messages()->attach(
            $rows->mapWithKeys(fn (object $row): array => [
                (int) $row->messages_id => ['users_id' => (int) $row->users_id, ...$copiedAt],
            ])->all()
        );

        $this->moveLastMessageForward($personChannel, (int) $rows->max('messages_id'));
    }

    /**
     * A second after now: Message::channels() lists a message's channels in the order it reached
     * them, and the lead's channel, where it was written this same second, has to stay the first.
     *
     * @return array{created_at: \Illuminate\Support\Carbon, updated_at: \Illuminate\Support\Carbon}
     */
    private function copiedAt(): array
    {
        $copiedAt = now()->addSecond();

        return ['created_at' => $copiedAt, 'updated_at' => $copiedAt];
    }

    /**
     * Compared in the database, not against the value this request loaded: two copies landing
     * together must not leave the older message as the channel's last one.
     */
    private function moveLastMessageForward(Channel $personChannel, int $messageId): void
    {
        Channel::query()
            ->whereKey($personChannel->getId())
            ->where(fn ($query) => $query
                ->whereNull('last_message_id')
                ->orWhere('last_message_id', '<', $messageId))
            ->update(['last_message_id' => $messageId]);

        if ((int) $personChannel->last_message_id < $messageId) {
            $personChannel->last_message_id = $messageId;
            $personChannel->syncOriginalAttribute('last_message_id');
        }
    }
}
