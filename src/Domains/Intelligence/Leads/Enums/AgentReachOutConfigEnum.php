<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Leads\Enums;

/**
 * Per-Lead config keys + status values for the AgentReachOut* outbound-first flow.
 * Read/write keys via $lead->get($key->value) / $lead->set($key->value, ...).
 * STATUS lifecycle: null → pending → in_progress → scheduled | sent | failed | skipped | muted.
 */
enum AgentReachOutConfigEnum: string
{
    public const string STATUS_PENDING = 'pending';
    public const string STATUS_IN_PROGRESS = 'in_progress';
    public const string STATUS_SCHEDULED = 'scheduled';
    public const string STATUS_SENT = 'sent';
    public const string STATUS_FAILED = 'failed';
    public const string STATUS_SKIPPED = 'skipped';
    public const string STATUS_MUTED = 'muted';

    /** On a message held by LeadConfigurationService::holdsFirstMessage(), so the delay command finds it. */
    public const string HELD_FIRST_MESSAGE_TAG = 'first-message-held';

    /** On a held message: how long after it is sent the voice agent calls. */
    public const string VOICE_FOLLOW_UP_MINUTES = 'voice_follow_up_minutes';

    /** Signs as the persona unconditionally; a company without it falls back to first-time-agent-engagement. */
    public const string EMAIL_TEMPLATE = 'first-time-agent-reach-out';

    case STATUS = 'agent_reach_out_status';
    case SENT_AT = 'agent_reach_out_sent_at';
    case REASON = 'agent_reach_out_reason';
    case CHANNELS_SENT = 'agent_reach_out_channels_sent';
    case LAST_ERROR = 'agent_reach_out_last_error';
}
