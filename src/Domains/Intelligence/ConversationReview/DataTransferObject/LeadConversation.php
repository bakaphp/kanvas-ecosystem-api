<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\ConversationReview\DataTransferObject;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;

/**
 * Everything said on a lead, whole: the span only says which part is under review.
 */
final readonly class LeadConversation
{
    /**
     * @param Collection<int, ConversationEntry> $entries oldest first
     * @param list<string> $notes what the team wrote on the lead up to the end of the span, oldest first
     * @param ?Carbon $firstMessageDueFrom when the lead came in, for one that got an automatic first message
     */
    public function __construct(
        public Lead $lead,
        public Collection $entries,
        public Carbon $from,
        public Carbon $to,
        public bool $handedOff = false,
        public bool $aiOn = true,
        public AgentAnswerLimits $answerLimits = new AgentAnswerLimits(),
        public ?Carbon $firstMessageDueFrom = null,
        public array $notes = [],
    ) {
    }

    /**
     * @return Collection<int, ConversationEntry>
     */
    public function messages(): Collection
    {
        return $this->entries->filter(fn (ConversationEntry $entry): bool => $entry->isMessage())->values();
    }

    /**
     * @return Collection<int, ConversationEntry>
     */
    public function inSpan(): Collection
    {
        return $this->entries
            ->filter($this->covers(...))
            ->values();
    }

    public function covers(ConversationEntry $entry): bool
    {
        return $entry->at->betweenIncluded($this->from, $this->to);
    }

    /**
     * The agent that spoke last in the span; a lead can have one agent for the first message and another
     * for the replies.
     */
    public function agentId(): ?int
    {
        return $this->inSpan()
            ->last(fn (ConversationEntry $entry): bool => $entry->fromAgent() && $entry->agentId !== null)
            ?->agentId;
    }

    public function firstDay(): string
    {
        return $this->from->copy()->setTimezone($this->lead->company->getTimezoneOrUtc())->toDateString();
    }

    public function lastDay(): string
    {
        return $this->to->copy()->setTimezone($this->lead->company->getTimezoneOrUtc())->toDateString();
    }

    public function lastMessageId(): ?int
    {
        return $this->inSpan()->last(fn (ConversationEntry $entry): bool => $entry->isMessage())?->id;
    }

    public function agent(): ?Agent
    {
        $agentId = $this->agentId();

        return $agentId === null ? null : Agent::query()
            ->fromApp($this->lead->app)
            ->fromCompany($this->lead->company)
            ->find($agentId);
    }

    /**
     * @return list<int>
     */
    public function agentIds(): array
    {
        return $this->inSpan()
            ->filter(fn (ConversationEntry $entry): bool => $entry->fromAgent())
            ->pluck('agentId')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    public function lastWroteAt(int $agentId): Carbon
    {
        return $this->inSpan()
            ->last(fn (ConversationEntry $entry): bool => $entry->fromAgent() && $entry->agentId === $agentId)
            ->at ?? $this->to;
    }

    /**
     * The AI read costs money, so it is only for what teaches something: both sides wrote in the span, or the
     * agent opened the conversation in it. A follow-up nobody answered is not read.
     */
    public function isWorthReading(): bool
    {
        $span = $this->inSpan();
        $opening = $this->messages()->first();

        return $span->contains(fn (ConversationEntry $entry): bool => $entry->fromAgent())
            && (
                $span->contains(fn (ConversationEntry $entry): bool => $entry->fromCustomer())
                || ($opening?->fromAgent() === true && $this->covers($opening))
            );
    }
}
