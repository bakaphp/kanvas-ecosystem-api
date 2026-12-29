<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\ConversationReview\Services;

use Baka\Support\Str;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\Guild\Customers\Enums\ConsentSignalEnum;
use Kanvas\Guild\Customers\Services\ConsentKeywordService;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\AgentAnswerLimits;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\ConversationEntry;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\ConversationFinding;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\LeadConversation;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\ToolRun;
use Kanvas\Intelligence\ConversationReview\Enums\ConversationProblemEnum;

/**
 * What code can tell is wrong with a conversation, with no model. A rule reads the whole thread, since the
 * handoff a promise needed may come the next day, and reports only what happened in the span.
 */
final class ConversationRulesService
{
    private const string BOOKING_TOOL = 'create_calendar_event';

    private const string HANDOFF_TOOL = 'handoff_lead';
    private const string TAKE_MESSAGE_TOOL = 'take_message';

    private const string EVERY_CHANNEL = '*';

    private const int ANSWER_WITHIN_MINUTES = 120;

    /** The first message this soon after an opt-out is its confirmation. */
    private const int OPT_OUT_CONFIRMATION_MINUTES = 10;

    private const int QUOTE_LENGTH = 200;

    /** A closing word asks for no answer. */
    private const string CLOSING = '/^(?:(?:ok(?:ay)?|thanks?|thank\s+you|you|so\s+much|great|perfect|got\s+it|sounds\s+good|awesome|'
        . 'will\s+do|cool|gracias|muchas|perfecto|listo|vale|bien)[\s.,!]*|[\p{So}\p{Sk}\x{FE0F}\x{200D}\s])+$/iu';

    /**
     * @return list<ConversationFinding>
     */
    public function findings(LeadConversation $conversation): array
    {
        $inSpan = $conversation->inSpan()->pluck('id')->all();

        return array_values(array_filter(
            [
                $this->promiseNotDone($conversation),
                $this->bookedWithNoHandoff($conversation),
                $this->unanswered($conversation),
                $this->slowAnswer($conversation),
                $this->slowFirstMessage($conversation),
                $this->wroteAfterOptOut($conversation),
                $this->repeated($conversation),
                $this->toolError($conversation),
                $this->sendFailed($conversation),
            ],
            fn (?ConversationFinding $finding): bool => $finding !== null
                && array_intersect($finding->messageIds, $inSpan) !== []
        ));
    }

    /**
     * Before the customer writes, only what the agent says it did itself: a lead can come in with a question,
     * and any first message says that somebody will be in touch.
     */
    private function promiseNotDone(LeadConversation $conversation): ?ConversationFinding
    {
        $lastRequest = 0;
        $promises = [];

        foreach ($conversation->messages() as $entry) {
            if ($entry->fromCustomer()) {
                $lastRequest = $entry->id;
            }

            if (! $entry->fromAgent()) {
                continue;
            }

            $promise = $lastRequest === 0
                ? TeamPromiseService::findOwn($entry->text)
                : TeamPromiseService::find($entry->text);

            if ($promise !== null && ! $this->teamKnows($conversation, $lastRequest)) {
                $promises[$entry->id] = $promise;
            }
        }

        return $promises === [] ? null : new ConversationFinding(
            problem: ConversationProblemEnum::PROMISE_NOT_DONE,
            detail: 'Said "' . $this->quote(end($promises)) . '" and no handoff ran.',
            messageIds: array_keys($promises),
        );
    }

    private function bookedWithNoHandoff(LeadConversation $conversation): ?ConversationFinding
    {
        $bookings = $this
            ->entriesWithTool(
                $conversation,
                fn (ToolRun $tool): bool => $tool->name === self::BOOKING_TOOL && $tool->worked()
            )
            ->reject(fn (ConversationEntry $booking): bool => $this->teamKnows($conversation, $booking->id));

        return $bookings->isEmpty() ? null : new ConversationFinding(
            problem: ConversationProblemEnum::BOOKED_NO_HANDOFF,
            detail: 'The appointment is on the calendar and no handoff ran.',
            messageIds: $bookings->pluck('id')->values()->all(),
        );
    }

    /**
     * Not when a person has the lead or the AI is off for it: then the answer is not the agent's to give.
     */
    private function unanswered(LeadConversation $conversation): ?ConversationFinding
    {
        $last = $conversation->messages()->last();

        if ($last === null
            || ! $last->fromCustomer()
            || $conversation->handedOff
            || ! $conversation->aiOn
            || $last->at->gt(now()->subMinutes(self::ANSWER_WITHIN_MINUTES))
            || ! $this->asksForAnswer($last)
        ) {
            return null;
        }

        return new ConversationFinding(
            problem: ConversationProblemEnum::CUSTOMER_UNANSWERED,
            detail: 'No answer to "' . $this->quote($last->text) . '" after '
                . (int) $last->at->diffInHours(now()) . ' hours.',
            messageIds: [$last->id],
        );
    }

    private function asksForAnswer(ConversationEntry $entry): bool
    {
        return ! $this->isOptOut($entry->text) && preg_match(self::CLOSING, $entry->text) !== 1;
    }

    /**
     * Only an answer the agent gave: nobody answering is `unanswered`. What a person answered, or what came in
     * after the lead was handed off, was not the agent's to answer.
     */
    private function slowAnswer(LeadConversation $conversation): ?ConversationFinding
    {
        $waiting = null;
        $optedOutOn = null;
        $personWrote = false;
        $late = [];

        foreach ($conversation->messages() as $entry) {
            if ($entry->fromCustomer()) {
                if ($this->isOptOut($entry->text)) {
                    // What comes next there confirms the opt-out and answers nothing.
                    $waiting = in_array($this->optOutScope($entry), [$waiting?->channel, self::EVERY_CHANNEL], true)
                        ? null
                        : $waiting;
                    $optedOutOn = $entry->channel;

                    continue;
                }

                // Messages in a row are one question, and the agent waits for the last. A nudge later is not.
                if ($this->asksForAnswer($entry)
                    && (
                        $waiting === null
                        || $waiting->at->diffInMinutes($entry->at) <= AgentAnswerLimits::LIMIT_MINUTES
                    )
                ) {
                    $waiting = $entry;
                }

                continue;
            }

            $confirmsOptOut = $entry->fromAgent() && $entry->channel === $optedOutOn;
            $optedOutOn = null;

            if ($confirmsOptOut && $waiting?->channel !== $entry->channel) {
                continue;
            }

            $limit = $waiting === null ? null : $conversation->answerLimits->forReplyAt($waiting->at, $personWrote);

            if ($limit !== null
                && $entry->fromAgent()
                && $conversation->covers($entry)
                && $this->minutesBetween($waiting->at, $entry->at) > $limit
                && ! $this->wasHandedOffBefore($conversation, $waiting)
            ) {
                $late[] = [
                    'question' => $waiting,
                    'answer' => $entry,
                    'limit' => $limit,
                    'waited' => $this->minutesBetween($waiting->at, $entry->at),
                ];
            }

            $personWrote = $personWrote || ! $entry->fromAgent();
            $waiting = null;
        }

        if ($late === []) {
            return null;
        }

        usort($late, fn (array $a, array $b): int => $b['waited'] <=> $a['waited']);
        $worst = $late[0];

        return new ConversationFinding(
            problem: ConversationProblemEnum::SLOW_ANSWER,
            detail: sprintf(
                'Answered "%s" after %d minutes, %s; the limit was %d.%s',
                $this->quote($worst['question']->text),
                $worst['waited'],
                $this->openOrClosed($conversation, $worst['question']->at),
                $worst['limit'],
                count($late) > 1 ? ' ' . count($late) . ' late answers in all.' : ''
            ),
            messageIds: array_merge(...array_map(
                fn (array $wait): array => [$wait['question']->id, $wait['answer']->id],
                $late
            )),
        );
    }

    /**
     * Whole minutes, or a finding could read "after 5 minutes; the limit was 5".
     */
    private function minutesBetween(Carbon $from, Carbon $to): int
    {
        return (int) $from->diffInMinutes($to);
    }

    private function wasHandedOffBefore(LeadConversation $conversation, ConversationEntry $question): bool
    {
        $handoffs = $this->entriesWithTool(
            $conversation,
            fn (ToolRun $tool): bool => $tool->name === self::HANDOFF_TOOL && $tool->worked()
        );

        // Handed off by a person or a workflow, nothing says when.
        return $handoffs->isEmpty()
            ? $conversation->handedOff
            : $handoffs->contains(fn (ConversationEntry $handoff): bool => $handoff->id < $question->id);
    }

    private function slowFirstMessage(LeadConversation $conversation): ?ConversationFinding
    {
        $first = $conversation->messages()->first();
        $cameIn = $conversation->firstMessageDueFrom;
        $limit = $cameIn === null ? null : $conversation->answerLimits->forFirstMessageAt($cameIn);

        if ($limit === null || $first?->fromAgent() !== true) {
            return null;
        }

        $waited = $this->minutesBetween($cameIn, $first->at);
        if ($waited <= $limit) {
            return null;
        }

        return new ConversationFinding(
            problem: ConversationProblemEnum::SLOW_FIRST_MESSAGE,
            detail: sprintf(
                'The first message went out %d minutes after the lead came in, %s; the limit was %d.',
                $waited,
                $this->openOrClosed($conversation, $cameIn),
                $limit
            ),
            messageIds: [$first->id],
        );
    }

    private function openOrClosed(LeadConversation $conversation, Carbon $at): string
    {
        return $conversation->answerLimits->isOpenAt($at) ? 'in open hours' : 'after hours';
    }

    /**
     * Per channel, since a STOP by text leaves the email open, unless the customer asked for no contact at all.
     */
    private function wroteAfterOptOut(LeadConversation $conversation): ?ConversationFinding
    {
        $optedOut = [];
        $confirmed = false;
        $sent = [];

        foreach ($conversation->messages() as $entry) {
            if ($entry->fromCustomer()) {
                if ($this->isOptOut($entry->text)) {
                    $optedOut[$this->optOutScope($entry)] = $entry->at;
                    $confirmed = false;
                } elseif (ConsentKeywordService::detect($entry->text) === ConsentSignalEnum::START) {
                    unset($optedOut[$entry->channel], $optedOut[self::EVERY_CHANNEL]);
                }

                continue;
            }

            $since = $optedOut[$entry->channel] ?? $optedOut[self::EVERY_CHANNEL] ?? null;

            if ($since === null || ! $entry->fromAgent()) {
                continue;
            }

            if (! $confirmed && $entry->at->lte($since->copy()->addMinutes(self::OPT_OUT_CONFIRMATION_MINUTES))) {
                $confirmed = true;

                continue;
            }

            $sent[] = $entry->id;
        }

        return $sent === [] ? null : new ConversationFinding(
            problem: ConversationProblemEnum::WROTE_AFTER_OPT_OUT,
            detail: count($sent) . ' message(s) sent after the customer asked for no more.',
            messageIds: $sent,
        );
    }

    private function optOutScope(ConversationEntry $optOut): string
    {
        return ConsentKeywordService::asksForWholePerson(ConsentKeywordService::extractReason($optOut->text))
            ? self::EVERY_CHANNEL
            : $optOut->channel;
    }

    /**
     * Per channel: the first message goes out by text and by email on purpose.
     */
    private function repeated(LeadConversation $conversation): ?ConversationFinding
    {
        $repeated = $conversation->messages()
            ->filter(fn (ConversationEntry $entry): bool => $entry->fromAgent() && $entry->text !== '')
            ->groupBy(fn (ConversationEntry $entry): string => $entry->channel . '|' . mb_strtolower($entry->text))
            ->filter(
                fn (Collection $same): bool => $same->count() > 1
                    && $same->contains(fn (ConversationEntry $entry): bool => $conversation->covers($entry))
            );

        return $repeated->isEmpty() ? null : new ConversationFinding(
            problem: ConversationProblemEnum::REPEATED_MESSAGE,
            detail: sprintf(
                'Sent %d times: "%s"',
                $repeated->first()->count(),
                $this->quote($repeated->first()->first()->text)
            ),
            messageIds: $repeated->flatten()->pluck('id')->all(),
        );
    }

    private function toolError(LeadConversation $conversation): ?ConversationFinding
    {
        $failed = [];

        foreach ($conversation->entries as $entry) {
            foreach ($entry->tools as $tool) {
                if ($tool->failed()) {
                    $failed[$tool->name] = ['id' => $entry->id, 'error' => $tool->error()];
                } elseif ($tool->worked()) {
                    unset($failed[$tool->name]);
                }
            }
        }

        return $failed === [] ? null : new ConversationFinding(
            problem: ConversationProblemEnum::TOOL_ERROR,
            detail: implode(' | ', array_map(
                fn (string $name, array $failure): string => $name . ': ' . $this->quote($failure['error']),
                array_keys($failed),
                $failed
            )),
            messageIds: array_values(array_unique(array_column($failed, 'id'))),
        );
    }

    private function sendFailed(LeadConversation $conversation): ?ConversationFinding
    {
        $failed = $conversation->messages()->filter(
            fn (ConversationEntry $entry): bool => $entry->fromAgent() && $entry->deliveryError !== null
        );

        return $failed->isEmpty() ? null : new ConversationFinding(
            problem: ConversationProblemEnum::SEND_FAILED,
            detail: $failed->first()->channel . ': ' . $this->quote($failed->first()->deliveryError),
            messageIds: $failed->pluck('id')->all(),
        );
    }

    /**
     * A handoff covers the lead for good. A message taken for the team covers only the request it was taken for.
     */
    private function teamKnows(LeadConversation $conversation, int $sinceId): bool
    {
        return $conversation->handedOff
            || $this->entriesWithTool(
                $conversation,
                fn (ToolRun $tool): bool => $tool->name === self::HANDOFF_TOOL && $tool->worked()
            )->isNotEmpty()
            || $this->entriesWithTool(
                $conversation,
                fn (ToolRun $tool): bool => $tool->name === self::TAKE_MESSAGE_TOOL && $tool->worked()
            )->contains(fn (ConversationEntry $entry): bool => $entry->id > $sinceId);
    }

    /**
     * @param callable(ToolRun): bool $matches
     * @return Collection<int, ConversationEntry>
     */
    private function entriesWithTool(LeadConversation $conversation, callable $matches): Collection
    {
        return $conversation->entries
            ->filter(fn (ConversationEntry $entry): bool => array_filter($entry->tools, $matches) !== [])
            ->values();
    }

    /**
     * A phrase counts in the customer's own words only: a quoted email carries our own "unsubscribe" footer.
     */
    private function isOptOut(string $text): bool
    {
        $ownWords = ConsentKeywordService::extractReason($text);

        return ConsentKeywordService::isStop($text) || (
            ConsentKeywordService::matchesNoContactPhrase($ownWords)
            && ! ConsentKeywordService::narrowsRequestScope($ownWords)
        );
    }

    private function quote(string $text): string
    {
        return Str::limit(Str::squish($text), self::QUOTE_LENGTH);
    }
}
