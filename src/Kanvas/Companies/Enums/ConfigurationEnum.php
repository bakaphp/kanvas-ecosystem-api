<?php

declare(strict_types=1);

namespace Kanvas\Companies\Enums;

enum ConfigurationEnum: string
{
    case WORKING_HOLIDAY_DAYS = 'working_holiday_days';
    case RECOGNIZED_HOLIDAY_DAYS = 'recognized_holiday_days';
    case WORKING_HOURS = 'work_hours';
    case WORKING_DAYS = 'working_days';
    case SPECIAL_DAYS = 'special_days';
    case COUNTRY_CODE = 'country_code';
    case HAVE_FOLLOW_UP = 'have_follow_up';
    case MESSAGE_MINUTES_INTERVAL = 'message_minutes_interval';
    case MAPPING_STATUS_CRM = 'mapping_status_crm';
    case UN_RESPONDED_SALESPERSON_MESSAGES = 'un_responded_salesperson_messages';
    case SUPPORT_MODE_HOLD_AFTER_HOURS = 'support_mode_hold_after_hours';
    case AI_MODE = 'ai_mode';
    case AI_WORKING_HOURS_DEFAULT_MODE = 'ai_working_hours_default_mode';
    case ALLOW_CALL_APPOINTMENTS = 'allow_call_appointments';
    case GIF_DURATION_SECONDS = 'engagement_gif_duration_seconds';
    case ENABLE_VIDEO_GIF_GENERATION = 'engagement_enable_video_gif_generation';
    case CHANNEL_ORDER = 'guild_channel_order';
    case FOLLOW_UP_ON_IS_CONTACTED = 'follow_up_on_is_contacted';
    case DEFAULT_SELECTED_CHANNEL = 'guild_default_selected_channel';
    case MANLY_HONDA = 'manly_honda';
    case IGNORE_SUB_SOURCE = 'ignore_sub_source';
    case USE_AGENT_LEAD_INTENT_TOOL = 'use_agent_lead_intent_tool';
    case CREATE_SOCIAL_CHANNELS_ON_CONTACT_SAVE = 'guild_create_social_channels_on_contact_save';

    /**
     * How long support mode waits for a human before the agent answers. Read by the dispatch delay, the
     * conversation review and the CRM note that tells the salesperson how long we waited: a note quoting
     * a different number than the wait it describes is worse than no note.
     */
    public const int UN_RESPONDED_SALESPERSON_MESSAGES_DEFAULT = 10;

    /** How long support mode holds a lead's first message, for a company that set nothing. */
    public const int MESSAGE_MINUTES_INTERVAL_DEFAULT = 60;
}
