<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\DataTransferObject;

use Baka\Support\Str;
use Kanvas\Intelligence\Agents\Helpers\ChatHelper;
use Spatie\LaravelData\Data;

/**
 * What an agent answers when it is asked to write to a customer nobody wrote to first: send this, or
 * do not send and why. The answer is a decision and never the message itself, so a refusal, an
 * apology or a note to staff cannot go out as one (it did: an agent's "I did not send a first
 * reach-out SMS to…" was texted to the customer it was about).
 */
final class AgentReachOutDecision extends Data
{
    private const string NO_REASON = 'The agent gave no reason.';

    public function __construct(
        public readonly bool $send,
        public readonly ?string $message = null,
        public readonly ?string $subject = null,
        public readonly ?string $reason = null,
        public readonly bool $customerAskedNoContact = false,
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

        $asked = 'Your answer is a decision, not the message: reply with one JSON object and nothing else. '
            . 'To send, ' . $send . ': "response" is delivered to the customer exactly as written'
            . ($withSubject ? ', and the subject line stays out of the body' : '') . '. ';

        return $mayDecline
            ? $asked . 'If this customer should not be written to, {"send": false, "reason": "<why, for the team>", '
                . '"customer_asked_no_contact": <true only when the customer asked not to be contacted>}: '
                . 'nothing is sent and the reason goes to the lead\'s owner.'
            : $asked . 'A message to this customer is already on its way on another channel, so this one is '
                . 'only about what to write here.';
    }

    /**
     * Null when the answer is not a decision. A message with no `send`, or prose, is read as nothing:
     * guessing that it was meant for the customer is how a refusal gets delivered.
     */
    public static function tryParse(string $answer): ?self
    {
        $record = ChatHelper::firstRecord(ChatHelper::extractJsonEnvelope($answer) ?? []);

        // Asked for first: an absent `send` filters to false, and a plain message would read as a decline.
        $send = isset($record['send']) && $record['send'] !== ''
            ? filter_var($record['send'], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE)
            : null;

        if ($send === null) {
            return null;
        }

        if (! $send) {
            return new self(
                send: false,
                reason: Str::trimmedStringOrNull($record['reason'] ?? null) ?? self::NO_REASON,
                customerAskedNoContact: filter_var(
                    $record['customer_asked_no_contact'] ?? false,
                    FILTER_VALIDATE_BOOL
                ),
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
        );
    }
}
