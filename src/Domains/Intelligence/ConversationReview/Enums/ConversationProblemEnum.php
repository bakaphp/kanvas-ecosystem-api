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
    case SLOW_ANSWER = 'slow_answer';
    case SLOW_FIRST_MESSAGE = 'slow_first_message';
    case WRONG_INTRODUCTION = 'wrong_introduction';
    case WRONG_NAME = 'wrong_name';
    case WRONG_VEHICLE = 'wrong_vehicle';
    case WRONG_HOURS = 'wrong_hours';
    case INTENT_IGNORED = 'intent_ignored';
    case MISSED_CREDIT_LINK = 'missed_credit_link';
    case MISSED_TRADE_LINK = 'missed_trade_link';
    case VEHICLE_GONE = 'vehicle_gone';
    case NOTE_IGNORED = 'note_ignored';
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
            self::SLOW_ANSWER => 'Answered the customer late',
            self::SLOW_FIRST_MESSAGE => 'Sent the first message late',
            self::WRONG_INTRODUCTION => 'Did not say who it is when it first wrote, or after a person wrote; or introduced itself twice',
            self::WRONG_NAME => 'Named the wrong business or salesperson, or left the business out of its first message',
            self::WRONG_VEHICLE => 'Talked about the wrong vehicle, or its first message left out the one the customer asked about',
            self::WRONG_HOURS => 'Gave wrong opening hours, or offered or booked a time the business is closed',
            self::INTENT_IGNORED => 'The first message does not answer why the customer got in touch',
            self::MISSED_CREDIT_LINK => 'The customer wanted financing and got no offer of the credit application',
            self::MISSED_TRADE_LINK => 'The customer wanted to trade in a vehicle and got no offer of the trade-in form',
            self::VEHICLE_GONE => 'The vehicle was not available and it offered no other or handed nobody the lead',
            self::NOTE_IGNORED => 'Did not follow an instruction in the notes of the lead',
            self::OTHER => 'Other',
        };
    }

    /**
     * What the messages, the tools and the clock prove. The rules alone report it: a model that reads the
     * same conversation twice answers differently. WROTE_AFTER_OPT_OUT is left to both: the rule takes the first
     * message after a STOP for its confirmation without reading what it says.
     */
    public function isProvedByRules(): bool
    {
        return match ($this) {
            self::PROMISE_NOT_DONE,
            self::BOOKED_NO_HANDOFF,
            self::CUSTOMER_UNANSWERED,
            self::REPEATED_MESSAGE,
            self::TOOL_ERROR,
            self::SEND_FAILED,
            self::SLOW_ANSWER,
            self::SLOW_FIRST_MESSAGE => true,
            default => false,
        };
    }

    /**
     * @return list<self>
     */
    public static function forAi(): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $problem): bool => ! $problem->isProvedByRules()
        ));
    }

    /**
     * What the problem takes off a conversation's 100. Only one the rules prove takes 50, and writing after an opt-out.
     */
    public function points(): int
    {
        return match ($this) {
            self::PROMISE_NOT_DONE,
            self::CUSTOMER_UNANSWERED,
            self::WROTE_AFTER_OPT_OUT => 50,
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
