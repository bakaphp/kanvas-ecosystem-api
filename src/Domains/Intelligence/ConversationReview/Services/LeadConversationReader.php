<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\ConversationReview\Services;

use Baka\Support\Str;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Enums\AgentMessageTypeEnum;
use Kanvas\Intelligence\Agents\Neuron\Stores\EntityRollupMessageStore;
use Kanvas\Intelligence\Agents\Repositories\AgentsRepository;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\AgentAnswerLimits;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\ConversationEntry;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\LeadConversation;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\ToolRun;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Leads\Enums\AgentReachOutConfigEnum;
use Kanvas\Intelligence\Leads\Services\FirstMessageEligibilityService;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Enums\MessageSenderTypeEnum;
use Kanvas\Social\Messages\Models\AppModuleMessage;
use Kanvas\Social\Messages\Models\Message;

/**
 * The lead conversations with activity in a span of days, each dealer's days in its own time zone.
 */
final class LeadConversationReader
{
    private const int CHUNK = 500;

    /** Widest distance between a dealer's day and the UTC one. */
    private const int MAX_OFFSET_HOURS = 14;

    private const int MAX_NOTES = 20;
    private const int MAX_NOTE = 500;

    public function __construct(
        private readonly Apps $app
    ) {
    }

    /**
     * @param string $from first day: Y-m-d, or a word like `yesterday`, which is each dealer's own
     * @param string $to last day, included
     * @param list<int> $leadIds only these, when given
     * @return Generator<int, LeadConversation>
     */
    public function read(
        string $from,
        string $to,
        ?Companies $company = null,
        array $leadIds = [],
    ): Generator {
        foreach ($this->leads($from, $to, $company, $leadIds) as $lead) {
            $conversation = $this->conversation($lead, ...$this->span($lead->company, $from, $to));

            // Its only activity can be a teammate's chat with an agent, or a message still held.
            if ($conversation->messages()->contains($conversation->covers(...))) {
                yield $conversation;
            }
        }
    }

    /**
     * @param list<int> $leadIds
     * @return Generator<int, Lead>
     */
    private function leads(
        string $from,
        string $to,
        ?Companies $company,
        array $leadIds,
    ): Generator {
        $query = fn (): Builder => Lead::query()->fromApp($this->app)->notDeleted();

        // Asked for by id, there is nothing to search the messages for.
        if ($leadIds !== []) {
            yield from $query()
                ->whereIn('id', $leadIds)
                ->when($company, fn (Builder $leads): Builder => $leads->fromCompany($company))
                ->orderBy('id')
                ->get();

            return;
        }

        foreach ($company !== null ? [$company] : $this->activeCompanies($from, $to) as $dealer) {
            foreach ($this->activeLeadIds($dealer, ...$this->span($dealer, $from, $to)) as $leadId) {
                $lead = $query()->fromCompany($dealer)->find($leadId);

                if ($lead instanceof Lead) {
                    yield $lead;
                }
            }
        }
    }

    /**
     * @return array{Carbon, Carbon}
     */
    private function span(Companies $company, string $from, string $to): array
    {
        $timezone = $company->getTimezoneOrUtc();

        return [
            Carbon::parse($from, $timezone)->startOfDay()->utc(),
            Carbon::parse($to, $timezone)->endOfDay()->utc(),
        ];
    }

    /**
     * @return Collection<int, Companies>
     */
    private function activeCompanies(string $from, string $to): Collection
    {
        $companyIds = $this->publicMessages(
            Carbon::parse($from, 'UTC')->startOfDay()->subHours(self::MAX_OFFSET_HOURS),
            Carbon::parse($to, 'UTC')->endOfDay()->addHours(self::MAX_OFFSET_HOURS)
        )->distinct()->pluck('companies_id');

        return Companies::query()->whereIn('id', $companyIds)->notDeleted()->orderBy('id')->get();
    }

    /**
     * @return list<int>
     */
    private function activeLeadIds(Companies $company, Carbon $start, Carbon $end): array
    {
        return $this->publicMessages($start, $end)
            ->fromCompany($company)
            ->pluck('id')
            ->chunk(self::CHUNK)
            ->flatMap(
                fn (Collection $messageIds): Collection => AppModuleMessage::query()
                    ->whereIn('message_id', $messageIds)
                    ->where('system_modules', Lead::class)
                    ->where('is_deleted', 0)
                    ->pluck('entity_id')
            )
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * @return Builder<Message>
     */
    private function publicMessages(Carbon $start, Carbon $end): Builder
    {
        return Message::query()
            ->fromApp($this->app)
            ->where('is_deleted', 0)
            ->where('is_public', 1)
            ->whereNotNull('sender_type')
            ->whereBetween('created_at', [$start, $end]);
    }

    private function conversation(Lead $lead, Carbon $start, Carbon $end): LeadConversation
    {
        $messages = AppModuleMessage::query()
            ->forEntity($lead)
            ->where('apps_id', $this->app->getId())
            ->where('is_deleted', 0)
            ->whereHas('message', fn (Builder $query): Builder => $query->where('is_deleted', 0))
            ->with(['message.messageType', 'message.channels'])
            ->orderBy('message_id')
            ->get()
            ->pluck('message')
            ->unique('id');

        return new LeadConversation(
            lead: $lead,
            entries: $this->entries($messages),
            from: $start,
            to: $end,
            handedOff: (bool) $lead->get(ConfigurationEnum::AGENT_HAND_OFF->value),
            aiOn: ! $lead->isAiMuted(),
            answerLimits: AgentAnswerLimits::for($lead),
            firstMessageDueFrom: $this->gotFirstMessage($lead) ? $lead->created_at : null,
            notes: $this->notes($messages, $end, $lead->company->getTimezoneOrUtc()),
        );
    }

    /**
     * Not by its first answer: that one is also written by a follow-up on an old lead.
     */
    private function gotFirstMessage(Lead $lead): bool
    {
        return FirstMessageEligibilityService::wasSent(
            $lead->get(AgentReachOutConfigEnum::STATUS->value),
            $lead->get(LeadConfigurationEnum::SENT_FIRST_MESSAGE_AT->value),
            null
        );
    }

    /**
     * Not the agents' own: a message that was not sent is kept as a note too, and instructs nobody.
     *
     * @param Collection<int, Message> $messages
     * @return list<string>
     */
    private function notes(Collection $messages, Carbon $end, string $timezone): array
    {
        return $messages
            ->filter(fn (Message $message): bool => $message->messageType?->verb === LeadMessageTypeEnum::NOTES->value
                && $message->created_at->lte($end)
                && MessageSenderTypeEnum::fromPayload($message->getMessage()) !== MessageSenderTypeEnum::AGENT)
            // A note imported from a CRM keeps its own date.
            ->sortBy('created_at')
            ->take(-self::MAX_NOTES)
            ->map(
                fn (Message $message): string => $message->created_at->copy()
                    ->setTimezone($timezone)
                    ->format('Y-m-d H:i')
                    . ' ' . Str::limit(Str::squish(Str::htmlToText($message->contentText())), self::MAX_NOTE)
            )
            ->values()
            ->all();
    }

    /**
     * Tools are filed before the reply they were called for, so they belong to the next thing the agent
     * wrote: when that is an answer to a teammate, the customer's conversation had no part in them.
     *
     * @param Collection<int, Message> $messages
     * @return Collection<int, ConversationEntry>
     */
    private function entries(Collection $messages): Collection
    {
        $customerFacing = $this->customerFacingAgentIds($messages);
        $entries = [];
        $tools = [];

        foreach ($messages as $message) {
            $payload = $message->getMessage();

            if (isset($payload['tool_calls']) || isset($payload['tool_results'])) {
                if (is_array($payload['tool_results'] ?? null)) {
                    $tools[] = $this->toolEntry($message, $payload['tool_results']);
                }

                continue;
            }

            $sender = MessageSenderTypeEnum::fromPayload($payload);
            if ($sender === null) {
                continue;
            }

            if ($this->isStaffSide($message, $payload, $customerFacing)) {
                $tools = $sender === MessageSenderTypeEnum::AGENT ? [] : $tools;

                continue;
            }

            // Held or private: the customer never got it.
            if (! $message->isPublic() || $message->isLocked()) {
                continue;
            }

            $entries = [...$entries, ...$tools, $this->messageEntry($message, $payload, $sender)];
            $tools = [];
        }

        return new Collection([...$entries, ...$tools]);
    }

    /**
     * @param list<array<string, mixed>> $results
     */
    private function toolEntry(Message $message, array $results): ConversationEntry
    {
        return new ConversationEntry(
            id: $message->getId(),
            at: $message->created_at,
            sender: null,
            tools: array_map(
                static fn (array $call): ToolRun => new ToolRun(
                    name: (string) ($call['name'] ?? ''),
                    arguments: (array) ($call['inputs'] ?? $call['arguments'] ?? []),
                    result: $call['result'] ?? null,
                ),
                array_values(array_filter($results, is_array(...)))
            ),
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function messageEntry(Message $message, array $payload, MessageSenderTypeEnum $sender): ConversationEntry
    {
        $delivery = (array) ($payload['delivery'] ?? []);
        $failed = ($delivery['status'] ?? null) === DeliveryStatusEnum::FAILED->value;

        return new ConversationEntry(
            id: $message->getId(),
            at: $message->created_at,
            sender: $sender,
            text: Str::htmlToText($message->contentText()),
            channel: (string) $message->messageType?->verb,
            agentId: isset($payload['agent_id']) ? (int) $payload['agent_id'] : null,
            deliveryError: $failed
                ? (string) ($delivery['error_message'] ?? $delivery['error_code'] ?? 'no error saved')
                : null,
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<int> $customerFacing
     */
    private function isStaffSide(Message $message, array $payload, array $customerFacing): bool
    {
        $verb = $message->messageType?->verb;

        return in_array($verb, [...EntityRollupMessageStore::INTERNAL_VERBS, LeadMessageTypeEnum::AI_CONTROL->value], true)
            || $message->channels->contains(fn (Channel $channel): bool => $channel->isInternalChannel())
            || ($verb === AgentMessageTypeEnum::CHAT->value
                && ! in_array((int) ($payload['agent_id'] ?? 0), $customerFacing, true));
    }

    /**
     * @param Collection<int, Message> $messages
     * @return list<int>
     */
    private function customerFacingAgentIds(Collection $messages): array
    {
        $chatAgents = $messages
            ->filter(fn (Message $message): bool => $message->messageType?->verb === AgentMessageTypeEnum::CHAT->value)
            ->map(fn (Message $message): int => (int) ($message->getMessage()['agent_id'] ?? 0))
            ->filter()
            ->unique()
            ->values()
            ->all();

        return AgentsRepository::getCustomerFacingIds($this->app, among: $chatAgents);
    }
}
