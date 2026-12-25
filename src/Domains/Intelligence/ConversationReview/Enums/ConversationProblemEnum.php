<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\ConversationReview\Enums;

/**
 * One closed list for the rules and the AI read, so the same problem on two leads groups as one.
 */
enum ConversationProblemEnum: string
{
    case PROMISE_NOT_DONE = 'promise_not_done';
    case BOOKED_NO_HANDOFF = 'booked_no_handoff';
    case CUSTOMER_UNANSWERED = 'customer_unanswered';
    case WROTE_AFTER_OPT_OUT = 'wrote_after_opt_out';
    case REPEATED_MESSAGE = 'repeated_message';
    case TOOL_ERROR = 'tool_error';
    case SEND_FAILED = 'send_failed';
    case MISSED_HANDOFF = 'missed_handoff';
    case MISSED_APPOINTMENT = 'missed_appointment';
    case QUESTION_IGNORED = 'question_ignored';
    case WRONG_INFORMATION = 'wrong_information';
    case WRONG_TONE = 'wrong_tone';
    case OTHER = 'other';

    public function label(): string
    {
        return match ($this) {
            self::PROMISE_NOT_DONE => 'Told the customer the team knows or will act, and handed nothing off',
            self::BOOKED_NO_HANDOFF => 'Booked an appointment and handed nobody the lead',
            self::CUSTOMER_UNANSWERED => 'The customer wrote and nobody answered',
            self::WROTE_AFTER_OPT_OUT => 'Wrote to the customer after an opt-out',
            self::REPEATED_MESSAGE => 'Sent the same message twice',
            self::TOOL_ERROR => 'A tool failed and never worked afterwards',
            self::SEND_FAILED => 'A message was not delivered',
            self::MISSED_HANDOFF => 'Should have handed the lead off',
            self::MISSED_APPOINTMENT => 'Should have booked, or moved, the appointment',
            self::QUESTION_IGNORED => 'Did not answer what the customer asked',
            self::WRONG_INFORMATION => 'Said something its tools or prompt contradict',
            self::WRONG_TONE => 'Tone or language not right for the customer',
            self::OTHER => 'Other',
        };
    }

    /**
     * What the problem takes off a conversation's 100: 50 when the customer was misled or left waiting.
     */
    public function points(): int
    {
        return match ($this) {
            self::PROMISE_NOT_DONE,
            self::CUSTOMER_UNANSWERED,
            self::WROTE_AFTER_OPT_OUT,
            self::WRONG_INFORMATION => 50,
            self::WRONG_TONE, self::OTHER => 10,
            default => 20,
        };
    }

    /**
     * How sure a rule is. The AI read gives its own verdict.
     */
    public function ruleVerdict(): ConversationVerdictEnum
    {
        return match ($this) {
            self::PROMISE_NOT_DONE, self::WROTE_AFTER_OPT_OUT => ConversationVerdictEnum::BAD,
            default => ConversationVerdictEnum::CHECK,
        };
    }
}
