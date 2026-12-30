<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Enums;

enum ConfigurationEnum: string
{
    case NAME = 'Intelligence';
    case GEMINI_KEY = 'kanvas-intelligence-gemini-key';
    case GEMINI_MODEL = 'kanvas-intelligence-gemini-model';
    case AI_PROVIDER = 'kanvas-intelligence-ai-provider';
    case AI_PROVIDER_BASE_URI = 'kanvas-intelligence-ai-provider-base-uri';
    case AI_PROVIDER_KEY = 'kanvas-intelligence-ai-provider-key';
    case AI_PROVIDER_MODEL = 'kanvas-intelligence-ai-provider-model';
    case BEDROCK_KEY = 'kanvas-intelligence-bedrock-key';
    case AI_FALLBACK_PROVIDER = 'kanvas-intelligence-ai-fallback-provider';
    case AI_FALLBACK_MODEL = 'kanvas-intelligence-ai-fallback-model';

    /**
     * The most tokens one long structured read (a PO, a statement) may write, per app. Unset keeps
     * `StructuredRead::MAX_OUTPUT_TOKENS`. Apart from the agents' `agent_max_output_tokens` on purpose: the
     * fallback model refuses the value agents run with.
     */
    case STRUCTURED_READ_MAX_OUTPUT_TOKENS = 'kanvas-intelligence-structured-read-max-output-tokens';

    /**
     * What reads an inbox document or a bank statement (`AgentProviderService::documentReadLlm()`). Unset is
     * Claude Sonnet on Bedrock, whatever the app runs on: the app's model left lines out of a long PO with no
     * error (`BedrockClientService::DOCUMENT_READ_MODEL`). A provider name (`gemini`, `bedrock`)
     * picks that one, `default` the app's own. The model setting names a model on it; unset keeps its default.
     * Unset on an environment with no Bedrock key, the app's own provider reads.
     */
    case DOCUMENT_READ_PROVIDER = 'kanvas-intelligence-document-read-provider';
    case DOCUMENT_READ_MODEL = 'kanvas-intelligence-document-read-model';

    case OPEN_AI_EMBEDDINGS_KEY = 'kanvas-intelligence-openai-embeddings-key';
    case OPEN_AI_EMBEDDINGS_MODEL = 'kanvas-intelligence-openai-embeddings-model';
    case PINECONE_API_KEY = 'kanvas-intelligence-pinecone-api-key';
    case PINECONE_INDEX_URL = 'kanvas-intelligence-pinecone-index-url';
    case AI_ASSIST_ENABLED = 'sales_assist_ai_assist_enabled';
    case AI_NOTES_CHANNEL_ENABLED = 'enable_ai_notes_channel';
    case AI_ASSIST_GREETING_MSG = 'ai_assist_greeting_msg';
    case AI_ASSIST_AGENT_ID = 'ai_assist_agent';
    case AGENT_HAND_OFF = 'agent_hand_off';
    case AGENT_HAND_OFF_TYPE = 'agent_hand_off_type';
    case AGENT_CHANNEL_TYPE = 'agent_channel_type';
    case LEAD_CONTEXT_INFO = 'lead_ai_agent_context_info';
    case LEAD_CONTACT_HISTORY = 'lead_ai_agent_contact_history';
    case LAST_MESSAGE_TIME = 'last_message_time';
    case LAST_MESSAGE = 'last_message';
    case MUTE_AI_AGENT = 'ai_control';
    case AI_AGENT_USER_ID = 'ai-agent-user-id';
    /** App or company setting: who gets the email listing leads with no first message. */
    case FIRST_MESSAGE_REPORT_RECIPIENTS = 'first_message_report_recipients';
    case FIRST_MESSAGE_ONLY_DURING_BUSINESS_HOURS = 'ai_agent_first_message_only_during_business_hours';
    case FIRST_MESSAGE_ONLY_DURING_OFF_BUSINESS_HOURS = 'ai_agent_first_message_only_during_off_business_hours';
    case AI_ENGAGEMENT_MESSAGE_ONLY_ONE_NOTIFICATION = 'ai_engagement_message_only_one_notification';
    case AI_MODE = 'ai_mode';
    case SUPPORT_MODE_DELAYED_RESPONSE = 'ai_agent_support_mode_delayed_response';
    case AGENT_AI_MODE = 'agent_ai_mode';
    case AI_ENABLE = 'ai';
    case NOTIFICATION_CHANNELS = 'notification_enabled_channels';
    case FIRST_ENGAGEMENT_NOTIFICATION_CHANNELS = 'first_engagement_notification_channels';
    case ENGAGEMENT_NOTIFICATION_CHANNELS = 'engagement_notification_channels';
    // When truthy on an app, that app's key may resolve voice agents across
    // apps (voiceAgentSpec by uuid, ignoring apps_id). Enable ONLY on the
    // trusted voice-runtime app; every other app-key stays app-scoped.
    case VOICE_RUNTIME_CROSS_APP = 'kanvas-intelligence-voice-runtime-cross-app';
    // Requested calls (request_call): the company's default calling agent and its collections agent
    // (agent ids), and the hours calls may be placed ({"days": [1..7], "opens": "09:00", "closes": "19:00"},
    // ISO weekdays, company timezone).
    case VOICE_CALLING_AGENT_ID = 'voice-calling-agent-id';
    case VOICE_COLLECTIONS_AGENT_ID = 'voice-collections-agent-id';
    case VOICE_CALLING_HOURS = 'voice-calling-hours';
    // How many calls on request may reach one person a day (company date): 1 when unset, 0 for no limit.
    case VOICE_CALLS_PER_PERSON_PER_DAY = 'voice-calls-per-person-per-day';
    // On a person: the calls requested to them, newest first.
    case VOICE_CALL_REQUESTS = 'voice_call_requests';
    // Company settings for every voice agent of the company: the id of one of the admin's LLM configs
    // (`agent_llm_configs`, the company's own or a global one) for the model a call switches to when its
    // own errors or stalls, and for the model that writes the end-of-call summary. `voiceAgentSpec`
    // sends provider, model and base URL, never the config's key. Unset, inactive or another company's
    // config: none, and the runtime keeps its env defaults.
    case VOICE_BACKUP_LLM_CONFIG = 'voice_backup_llm_config_id';
    case VOICE_SUMMARY_LLM_CONFIG = 'voice_summary_llm_config_id';
    // App setting: the follow-up v2 engine runs for this app's companies.
    case USE_LEAD_FOLLOW_UP_V2 = 'use_lead_follow_up_v2';
    case LEAD_FOLLOW_UP_DISABLED = 'lead_follow_up_disabled';
    // Company setting: minutes a CRM pull stays fresh before the follow-up engine pulls again.
    case LEAD_FOLLOW_UP_SYNC_INTERVAL_MINUTES = 'lead_follow_up_sync_interval_minutes';
    // Company setting: leads created before this date are never followed up. Unset = all leads.
    case LEAD_FOLLOW_UP_START_DATE = 'lead_follow_up_start_date';
    // Company setting: minutes added to the stage interval while the lead is in support mode. Unset = none.
    case LEAD_FOLLOW_UP_SUPPORT_DELAY_MINUTES = 'lead_follow_up_support_delay_minutes';
    // Agent setting: company ids the agent may READ besides its own; writes stay on the home company.
    case AGENT_READ_ACCESS_COMPANIES = 'agent-read-access-companies';
}
