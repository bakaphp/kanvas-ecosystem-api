<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\DataTransferObject;

use Baka\Support\Str;
use Kanvas\Intelligence\Agents\Exceptions\AgentMessageNotSentException;
use Kanvas\Intelligence\Agents\Helpers\ChatHelper;
use RuntimeException;
use Spatie\LaravelData\Data;

/**
 * What an agent answers when its words would go to a customer (a first reach-out, a reply, a
 * follow-up, an invoice reminder): send this, or do not send and why. The answer is a decision and
 * never the message itself, so a refusal, an apology or a note to staff cannot go out as one.
 */
final class AgentSendDecision extends Data
{
    private const string NO_REASON = 'The agent gave no reason.';

    private const int REJECTED_ANSWER_SHOWN = 2000;

    private const string ASK = 'Your answer is a decision, not the message';

    /** Who a declined message is waiting on, when the agent was asked to say. */
    public const string PENDING_SALESPERSON = 'salesperson';
    public const string PENDING_CUSTOMER = 'customer';

    /** Where the ask starts in a reply's prompt: everything after it is ours, not the person's. */
    private const string ASKED = "\n\n[" . self::ASK;

    public function __construct(
        public readonly bool $send,
        public readonly ?string $message = null,
        public readonly ?string $subject = null,
        public readonly ?string $reason = null,
        public readonly bool $customerAskedNoContact = false,
        public readonly bool $advanceStage = false,
        public readonly ?string $pending = null,
        public readonly ?string $need = null,
        public readonly ?string $resumeAt = null,
    ) {
    }

    /**
     * How the shape is asked for, in the turn that asks for the message.
     *
     * @param bool $mayDecline false once a message for the lead is filed on another channel: the
     *                         question of whether to write is settled, only this channel's message is asked for
     */
    public static function instruction(bool $withSubject, bool $mayDecline = true): string
    {
        $send = $withSubject
            ? '{"send": true, "subject": "<concise email subject>", "response": "<the email body>"}'
            : '{"send": true, "response": "<the message>"}';

        $asked = self::ASK . ': reply with one JSON object and nothing else. '
            . 'To send, ' . $send . ': "response" is delivered to the customer exactly as written'
            . ($withSubject ? ', and the subject line stays out of the body' : '') . '. ';

        return $mayDecline
            ? $asked . 'If nothing should be sent to this customer now, '
                . '{"send": false, "reason": "<why, for the team>", '
                . '"customer_asked_no_contact": <true only when the customer asked not to be contacted>}: '
                . 'nothing is sent and the reason is kept for the team.'
            : $asked . 'A message to this customer is already on its way on another channel, so this one is '
                . 'only about what to write here.';
    }

    /**
     * A reply turn's prompt: the person's words, then the ask.
     */
    public static function askedOf(string $prompt): string
    {
        return $prompt . "\n\n[" . self::instruction(withSubject: false) . ']';
    }

    /**
     * What a record of the turn (company memory) keeps of a prompt askedOf() made, the second ask
     * included: the person's words. The ask is prompt, not conversation, and recalled into a later
     * turn it would read as something the person said.
     */
    public static function withoutAsk(string $prompt): string
    {
        $at = strpos($prompt, self::ASKED);

        return $at === false ? $prompt : rtrim(substr($prompt, 0, $at));
    }

    public static function wasAsked(string $prompt): bool
    {
        return str_contains($prompt, self::ASKED);
    }

    /**
     * The decision in what the agent answered. One that is not a decision is asked for once more,
     * because an agent tuned to return the bare message will give one.
     *
     * @param string $request what the agent was asked; it is asked again whole, because a
     *                        customer-facing history keeps a turn's tool calls and nothing else, so
     *                        neither the request nor the rejected answer is there to read
     * @param callable(string): string $ask one more turn of the agent
     *
     * @throws AgentMessageNotSentException when the agent declines, or never answers with a decision
     */
    public static function settle(string $request, string $answer, callable $ask, bool $mayDecline = true): self
    {
        $decision = self::tryParse($answer);

        if ($decision === null) {
            $answer = $ask(
                $request . "\n\nYou were asked this a moment ago and answered:\n"
                . Str::limit($answer, self::REJECTED_ANSWER_SHOWN)
                . "\n\nThat is not the JSON object asked for, so nothing was sent. Answer again with only "
                . 'the JSON object.'
            );
            $decision = self::tryParse($answer) ?? throw AgentMessageNotSentException::unreadable($answer);
        }

        if ($decision->send) {
            return $decision;
        }

        // Not on offer when the question is settled: a refusal there is one more answer that is not
        // a message.
        throw $mayDecline
            ? AgentMessageNotSentException::declined($decision, $answer)
            : AgentMessageNotSentException::unreadable($answer);
    }

    /**
     * The decision for a caller that has no second ask: the follow-up skips the tick and tries again
     * on the next one, with the answer in the report.
     *
     * @throws RuntimeException when the answer is not a decision
     */
    public static function parse(string $answer): self
    {
        return self::tryParse($answer) ?? throw new RuntimeException(
            'The agent answered without a send decision: ' . Str::limit($answer, self::REJECTED_ANSWER_SHOWN)
        );
    }

    /**
     * Null when the answer is not a decision. A message with no `send`, or prose, is read as nothing:
     * guessing that it was meant for the customer is how a refusal gets delivered.
     */
    public static function tryParse(string $answer): ?self
    {
        $record = ChatHelper::firstRecord(ChatHelper::extractJsonEnvelope($answer) ?? []);

        // `should_respond` is the follow-up agents' name for it, kept in prompts companies have rewritten.
        $flag = $record['send'] ?? $record['should_respond'] ?? null;

        // Asked for first: an absent flag filters to false, and a plain message would read as a decline.
        $send = $flag !== null && $flag !== ''
            ? filter_var($flag, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE)
            : null;

        if ($send === null) {
            return null;
        }

        $reason = Str::trimmedStringOrNull($record['reason'] ?? null);
        $advanceStage = filter_var($record['advance_stage'] ?? false, FILTER_VALIDATE_BOOL);

        if (! $send) {
            return new self(
                send: false,
                reason: $reason ?? self::NO_REASON,
                customerAskedNoContact: filter_var(
                    $record['customer_asked_no_contact'] ?? false,
                    FILTER_VALIDATE_BOOL
                ),
                advanceStage: $advanceStage,
                pending: Str::trimmedStringOrNull($record['pending'] ?? null),
                need: Str::trimmedStringOrNull($record['need'] ?? null),
                resumeAt: Str::trimmedStringOrNull($record['resume_at'] ?? null),
            );
        }

        $reply = ChatHelper::replyField($record);

        if ($reply === null) {
            return null;
        }

        return new self(
            send: true,
            message: ChatHelper::tidyReply($reply),
            subject: ChatHelper::subjectField($record),
            reason: $reason,
            advanceStage: $advanceStage,
        );
    }
}
