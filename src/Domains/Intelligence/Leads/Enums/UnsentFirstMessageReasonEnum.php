<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Leads\Enums;

/**
 * Why a lead has no first message, in the words a sales manager reads.
 */
enum UnsentFirstMessageReasonEnum: string
{
    case ALREADY_SENT = 'the first message was already sent';
    case IN_PROGRESS = 'a first message is being written right now';
    case NEVER_FINISHED = 'started and never finished';
    case HELD = 'support mode: held, still waiting';
    case HELD_NEVER_SENT = 'support mode: held and never sent';
    case NO_SETUP = 'dealer has no first message set up';
    case OLD_SETUP = 'dealer uses the old first message rule, which cannot be sent by hand';
    case SEVERAL_AGENTS = 'several agents send first messages here and no rule picks one for this lead';
    case NOT_ACTIVE = 'lead is not active';
    case NO_CUSTOMER = 'no customer on the lead';
    case CONVERSATION_ALREADY_OPEN = 'conversation was already open';
    case DO_NOT_CONTACT = 'customer asked not to be contacted';
    case NO_CONTACT_INFO = 'no usable phone or email';
    case FIRST_MESSAGE_OFF = 'first message is off for this lead type';
    case AI_OFF = 'AI is off';
    case AI_OFF_ON_ARRIVAL = 'AI was off at the hour the lead came in';
    case AI_TURNED_OFF = 'AI was on when the lead came in and off when the message was due';
    case NOT_IN_CRM = 'support mode: held and dropped, the lead has no id in the CRM';
    case COMPANY_AI_OFF = 'AI is off for the dealer';
    case SOURCE_NOT_ALLOWED = 'the agent does not write to this lead source';
    case SALESPERSON_ANSWERED = 'a salesperson answered first';
    case SALESPERSON_FIRST_IN_SUPPORT = 'support mode: salesperson got there first';
    case APPOINTMENT_BOOKED_IN_SUPPORT = 'support mode: an appointment was booked first';
    case ALREADY_CONTACTED = 'already contacted';
    case NOTHING_STARTED_IT = 'nothing started it (came in late or by the command?)';
    case NEVER_STARTED_THEN_CONTACTED = 'nothing started it, and a salesperson contacted the lead later';

    /**
     * Whether the message should have gone out and the system is why it did not. Every other reason is
     * the dealer's configuration, the customer or a salesperson: nothing to fix.
     */
    public function needsReview(): bool
    {
        return match ($this) {
            self::NEVER_FINISHED,
            self::HELD_NEVER_SENT,
            self::AI_TURNED_OFF,
            self::NOT_IN_CRM,
            self::NOTHING_STARTED_IT,
            self::NEVER_STARTED_THEN_CONTACTED => true,
            default => false,
        };
    }

    /**
     * The reason AgentReachOutAction and its callers save on a lead they skipped.
     */
    public static function fromSkip(string $saved): ?self
    {
        return match (true) {
            $saved === 'first_message_disabled' => self::FIRST_MESSAGE_OFF,
            $saved === 'lead_not_active' => self::NOT_ACTIVE,
            $saved === 'conversation_already_open' => self::CONVERSATION_ALREADY_OPEN,
            $saved === 'do_not_contact' => self::DO_NOT_CONTACT,
            $saved === 'no_contact_info' => self::NO_CONTACT_INFO,
            $saved === 'contacted_by_salesperson_before_delay' => self::SALESPERSON_FIRST_IN_SUPPORT,
            $saved === 'answered_before_delay' => self::ALREADY_CONTACTED,
            $saved === 'appointment_booked_before_delay' => self::APPOINTMENT_BOOKED_IN_SUPPORT,
            $saved === 'crm_id_missing' => self::NOT_IN_CRM,
            str_starts_with($saved, 'source_not_allowed') => self::SOURCE_NOT_ALLOWED,
            default => null,
        };
    }
}
