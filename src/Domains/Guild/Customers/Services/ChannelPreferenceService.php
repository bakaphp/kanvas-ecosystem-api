<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Services;

use Baka\Support\Str;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Kanvas\Guild\Customers\Actions\SyncContactChannelsVisibilityAction;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Guild\Leads\Services\LeadChannelService;
use Kanvas\Social\Channels\Actions\CreateChannelAction;
use Kanvas\Social\Channels\DataTransferObject\Channel as ChannelDto;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Enums\ChannelCategoryEnum;
use Kanvas\Social\Messages\Models\Message;

/**
 * Where a customer is reached is the person's first and their lead's second: a conversation is held
 * with the person, so what is remembered lands on the person and on the lead it concerns.
 *
 * The preferred channel differs between the two. The person keeps the conversation itself; a lead
 * keeps its own SMS, email or WhatsApp channel, because that is the list the reply box selects from.
 *
 * Two kinds of writer. A message that was really exchanged (`remember*`) is the latest word and
 * overwrites both. A default or a guess (`suggest*`: a new lead's default channel, a medium read
 * off the contacts a CRM sent) is written on its lead as always and fills the person only where
 * they have nothing yet, so it never replaces what a real message said.
 */
class ChannelPreferenceService
{
    /**
     * @var list<string> slugs of the channels that are a record's history or its assistant, never a conversation
     */
    protected const array NOT_A_CONVERSATION = [
        LeadChannelService::SLUG_PREFIX,
        PeopleChannelService::SLUG_PREFIX,
        'ai-assist-',
    ];

    /**
     * Two deliveries of one send (a text and an email) finish together and each writes several
     * keys: held for the few writes only, and never waited on for long.
     */
    protected const int LOCK_SECONDS = 10;
    protected const int LOCK_WAIT_SECONDS = 1;

    protected ?Lead $lead;
    protected ?People $people;

    /**
     * @param Lead|People $entity a lead stands for its person too
     * @param Lead|null $about for a person, the lead the message is about; without one, or with one
     *                         that is not theirs, their active lead
     */
    public function __construct(Lead|People $entity, ?Lead $about = null)
    {
        if ($entity instanceof Lead) {
            $this->lead = $entity;
            $this->people = $entity->people;

            return;
        }

        $this->people = $entity;
        $this->lead = $about !== null && (int) $about->people_id === (int) $entity->getId()
            ? $about
            : LeadsRepository::getPeopleActiveLead($entity);
    }

    /**
     * The conversation a message is in, among the channels it is attached to: a lead's message is
     * also on its lead's and its person's history.
     */
    public static function conversationOf(Message $message): ?Channel
    {
        return $message->channels()
            ->get()
            ->first(fn (Channel $channel): bool => self::isCustomerConversation($channel));
    }

    /**
     * Notes, AI Assist and a record's default channel are staff's, and a record's history channels
     * only mirror what a conversation already holds: none is a place the customer was reached on.
     */
    public static function isCustomerConversation(Channel $channel): bool
    {
        return ! $channel->is_deleted
            && ! $channel->isDefaultChannel()
            && ! $channel->isInternalChannel()
            && ! Str::startsWith((string) $channel->slug, self::NOT_A_CONVERSATION);
    }

    /**
     * @param string $medium sms, email or whatsapp
     */
    public function rememberMedium(string $medium): bool
    {
        return $this->remember([ConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value => $medium]);
    }

    /**
     * A message to or from the customer just went through this conversation.
     *
     * @param string|null $medium sms, email or whatsapp, when the customer wrote on it; a message of
     *                            ours leaves the medium alone, because the medium is what an agent
     *                            reads to pick its channel and an import reads as "already started"
     *
     * @return bool false when the channel is not a customer conversation, or the person was busy
     */
    public function rememberChannelUsed(Channel $channel, ?string $medium = null): bool
    {
        return self::isCustomerConversation($channel)
            && $this->remember(
                array_filter([
                    ConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value => $medium,
                    ConfigurationEnum::LAST_CONTACT_USED->value => $this->contactOf($channel)?->getId(),
                ]),
                preferred: $channel
            );
    }

    /**
     * @param string $medium sms, email or whatsapp
     */
    public function suggestMedium(string $medium): bool
    {
        return $this->remember(
            [ConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value => $medium],
            onlyWherePersonHasNone: true
        );
    }

    public function suggestPreferredChannel(Channel $channel): bool
    {
        return self::isCustomerConversation($channel)
            && $this->remember([], preferred: $channel, onlyWherePersonHasNone: true);
    }

    /**
     * The lead's channel for the medium of this conversation: the conversation when it is the
     * lead's, else the lead's one for the same address, else its first on that medium, else one
     * opened for it. Hidden ones are not offered to write from. Null leaves the lead's preference
     * as it was.
     */
    protected function leadChannelFor(Lead $lead, Channel $conversation): ?Channel
    {
        $channels = $lead->socialChannels()
            ->orderBy('id')
            ->get()
            ->filter(fn (Channel $channel): bool => $channel->is_public && self::isCustomerConversation($channel));
        $medium = self::mediumOf($conversation);

        return $channels->firstWhere('uuid', $conversation->uuid)
            ?? $channels->firstWhere('slug', $conversation->slug)
            ?? ($medium === null
                ? null
                : $channels->first(fn (Channel $channel): bool => self::mediumOf($channel) === $medium)
                    ?? $this->openLeadChannel($lead, $conversation, $medium));
    }

    /**
     * An inbound message turns the lead's channel into the person's conversation, which leaves the
     * lead with none to write from. WhatsApp stays the person's alone.
     */
    protected function openLeadChannel(Lead $lead, Channel $conversation, ChannelCategoryEnum $medium): ?Channel
    {
        if (! in_array($medium, [ChannelCategoryEnum::SMS, ChannelCategoryEnum::EMAIL], true)) {
            return null;
        }

        $channel = new CreateChannelAction(new ChannelDto(
            apps: $lead->app,
            companies: $lead->company,
            users: $lead->user,
            entity_id: $lead->getId(),
            entity_namespace: Lead::class,
            name: ucfirst($medium->value) . ' ' . $lead->getId(),
            slug: $conversation->slug,
        ))->execute();

        // It answers with the lead's existing one for this address, removed or hidden included.
        return $channel->is_public && ! $channel->is_deleted ? $channel : null;
    }

    /**
     * Which of the person's contacts the conversation is held on. Null when none of theirs has that
     * address (a group, a removed contact), and the last one known stays.
     */
    protected function contactOf(Channel $conversation): ?Contact
    {
        // An agent's own mailbox prefixes the slug, and one made from a lead's email keeps its case.
        $slug = preg_replace('/^agent-\d+-(?=email-)/', '', mb_strtolower((string) $conversation->slug));

        return $this->people?->contacts()->orderBy('id')->get(['id', 'contacts_types_id', 'value'])->first(
            fn (Contact $contact): bool => in_array(
                $slug,
                SyncContactChannelsVisibilityAction::channelSlugs(
                    (int) $contact->contacts_types_id,
                    (string) $contact->value
                ),
                true
            )
        );
    }

    /**
     * Null for a slug that names no medium, so two unknown ones never pass for the same.
     */
    protected static function mediumOf(Channel $channel): ?ChannelCategoryEnum
    {
        return ChannelCategoryEnum::tryFrom(ChannelCategoryEnum::getLeadChannelName((string) $channel->slug));
    }

    /**
     * The person first: an import reads the medium on the lead as "already started", so the lead
     * is written last and a write that fails halfway is done again on the retry.
     *
     * Only the person's write waits its turn, and gives up rather than hold a send: the lead's is
     * always made, because that marker is what keeps a pull from starting the lead a second time.
     *
     * @param array<string, string|int> $preferences
     *
     * @return bool false when another write held the person and theirs was skipped
     */
    protected function remember(
        array $preferences,
        ?Channel $preferred = null,
        bool $onlyWherePersonHasNone = false
    ): bool {
        $wroteOnPeople = $this->people === null
            || $this->rememberOnPeople(
                $this->people,
                $this->withPreferred($preferences, $preferred),
                $onlyWherePersonHasNone
            );

        if ($this->lead !== null) {
            $this->writeOn($this->lead, $this->withPreferred(
                $preferences,
                $preferred !== null ? $this->leadChannelFor($this->lead, $preferred) : null
            ));
        }

        return $wroteOnPeople;
    }

    /**
     * @param array<string, string|int> $preferences
     *
     * @return array<string, string|int>
     */
    protected function withPreferred(array $preferences, ?Channel $channel): array
    {
        return $channel === null
            ? $preferences
            : [...$preferences, ConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value => $channel->uuid];
    }

    /**
     * @param array<string, string|int> $preferences
     */
    protected function rememberOnPeople(People $people, array $preferences, bool $onlyWhereTheyHaveNone): bool
    {
        $write = function () use ($people, $preferences, $onlyWhereTheyHaveNone): void {
            $this->writeOn(
                $people,
                $onlyWhereTheyHaveNone
                    ? array_filter(
                        $preferences,
                        fn (string $key): bool => $people->get($key) === null,
                        ARRAY_FILTER_USE_KEY
                    )
                    : $preferences
            );
        };

        try {
            Cache::lock('guild:channel-preference:people-' . $people->getId(), self::LOCK_SECONDS)
                ->block(self::LOCK_WAIT_SECONDS, $write);
        } catch (LockTimeoutException) {
            Log::info('Channel preference not saved on the person: another write held it', [
                'people_id' => $people->getId(),
                'lead_id' => $this->lead?->getId(),
                'keys' => array_keys($preferences),
            ]);

            return false;
        }

        return true;
    }

    /**
     * set() is a Redis write plus custom-field upserts, and the inbound pipeline calls this on
     * every message for the life of the conversation: only a value that changed is written.
     *
     * @param array<string, string|int> $preferences
     */
    protected function writeOn(Lead|People $entity, array $preferences): void
    {
        foreach ($preferences as $key => $value) {
            if ($entity->get($key) !== $value) {
                $entity->set($key, $value);
            }
        }
    }
}
