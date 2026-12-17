<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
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
 * about them on it, plus a copy of everything said on the AI Assist channel of each of their leads.
 */
class PeopleAiAssistChannelService
{
    public function findForPeople(People $people): ?Channel
    {
        return Channel::query()
            ->fromApp($people->app)
            ->fromCompany($people->company)
            ->where('slug', SessionChannelService::aiAssistSlug($people))
            ->notDeleted()
            ->first();
    }

    /**
     * A message just written on a lead's AI Assist channel, on the person's too. Attached, not
     * posted: posting runs the channel's `updated` rule, and the assistant would answer the same
     * question a second time, on the person's channel.
     */
    public function copyMessage(Message $message, Channel $personChannel): void
    {
        $attached = $personChannel->attachMessage($message, attachedAt: $this->afterTheOriginal());
        $this->advanceLastMessage($personChannel, (int) $message->getId());

        // Whoever has the person's channel open sees it arrive, the same as on the lead's.
        if ($attached && $message->isBroadcastable()) {
            ChannelMessageCreatedEvent::dispatch($personChannel, $message);
        }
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

        $attachedAt = $this->afterTheOriginal();

        $personChannel->messages()->attach(
            $missing->map(fn ($usersId): array => [
                'users_id' => (int) $usersId,
                'created_at' => $attachedAt,
                'updated_at' => $attachedAt,
            ])->all()
        );

        $this->advanceLastMessage($personChannel, (int) $missing->keys()->max());
    }

    /**
     * A second after now: Message::channels() lists a message's channels in the order it reached
     * them, and the lead's channel, where it was written this same second, has to stay the first.
     */
    private function afterTheOriginal(): Carbon
    {
        return now()->addSecond();
    }

    /**
     * Compared in the database, not against the value this request loaded: two copies landing
     * together must not leave the older message as the channel's last one.
     */
    private function advanceLastMessage(Channel $personChannel, int $messageId): void
    {
        Channel::query()
            ->whereKey($personChannel->getId())
            ->where(
                fn (Builder $query) => $query
                    ->whereNull('last_message_id')
                    ->orWhere('last_message_id', '<', $messageId)
            )
            ->update(['last_message_id' => $messageId]);
    }
}
