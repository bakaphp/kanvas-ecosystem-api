<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Enums;

/**
 * Per-app switches for how a Neuron agent's run itself behaves, as opposed to what it remembers
 * (KnowledgeConfigurationEnum).
 */
enum AgentRunConfigurationEnum: string
{
    case DURABLE_RUNS = 'agent_durable_runs_enabled';

    /** A per-app history cap in tokens; unset or 0 keeps `kanvas.agents.max_history_tokens`. */
    case MAX_HISTORY_TOKENS = 'agent_max_history_tokens';

    /**
     * The model that writes history summaries, when it should not be the agent's own (a thinking model
     * at full price). The provider defaults to the agent's; the app's key for that provider applies.
     */
    case SUMMARY_PROVIDER = 'agent_summary_llm_provider';
    case SUMMARY_MODEL = 'agent_summary_llm_model';

    /**
     * A COMPANY setting: the id of an `agent_llm_configs` row (the admin's LLM configs, with their own
     * key and base URI) that writes summaries for every agent of that company. Wins over the two app
     * settings above. Company-level because LLM configs are company rows.
     */
    case SUMMARY_LLM_CONFIG = 'agent_summary_llm_config_id';

    /**
     * Dynamic tool selection: granted catalog tools and MCP toolkits start a turn out of the prompt and
     * the model finds them through `tool_search`. On by default; `0` sends every tool on every round.
     */
    case TOOL_SEARCH = 'agent_tool_search_enabled';
    /**
     * How hard Gemini thinks before each step of a chat turn. A level ("minimal", "low", "medium",
     * "high") sets `thinkingLevel`; an integer sets `thinkingBudget` for the models that take one. Unset
     * leaves the model's default. An LLM config that carries its own `thinkingConfig` wins.
     */
    case GEMINI_THINKING = 'agent_gemini_thinking';

    /**
     * The most tokens Claude on Bedrock may write in one model call, thinking included. Unset keeps
     * `AgentProviderService::DEFAULT_CLAUDE_MAX_OUTPUT_TOKENS`. An LLM config that carries its own
     * `maxTokens` wins.
     */
    case MAX_OUTPUT_TOKENS = 'agent_max_output_tokens';

    /**
     * The rolling lead summary: a lead's older history is kept as a coverage-tracked summary with open
     * commitments, caught up before the reply whenever the window drops a row it does not cover. On by
     * default; `0` turns it off for an app.
     */
    case LEAD_SUMMARY = 'agent_lead_summary_enabled';

    /**
     * The facts this business tracks in a lead summary beyond the generic sections: a JSON list of keys
     * or of `{key, description}` objects, named after lead custom fields (`vehicle_of_interest`,
     * `trade_in`) so the lead record's value is shown to the summary model as known data. App setting,
     * or a COMPANY setting of the same name that wins over it.
     */
    case LEAD_SUMMARY_KEYS = 'agent_lead_summary_keys';

    /**
     * A chat whose agent handed work to another agent hears "still working" after ten silent minutes
     * (`PostStillWorkingUpdateJob`). Off by default: the update is posted into every such chat of the
     * app, lands in the agent's transcript and is pushed to Slack or WhatsApp when the chat lives there.
     */
    case STILL_WORKING_UPDATES = 'agent_still_working_updates_enabled';

    /**
     * An agent that handed a task to another hears, in the conversation the work was asked in, when the
     * task starts, when its run is working on the factory Mac, when it waits for the Mac, when it could
     * not start, and when a step finishes or gets stuck (`ReportTaskProgressJob`). Off by default for the
     * same reason as the still-working update.
     */
    case TASK_PROGRESS_UPDATES = 'agent_task_progress_updates_enabled';

    /**
     * A picture, voice note or document saved on a message is described once, when it is saved, so an
     * agent reading the conversation later knows what was sent (`DescribeMessageFilesActivity`). On by
     * default for a company that has an agent; `0` turns it off for an app.
     */
    case ATTACHMENT_DESCRIPTIONS = 'agent_attachment_descriptions_enabled';

    /**
     * The model that writes those descriptions. Unset is the cheapest one that reads a picture on the
     * app's provider, never the agent's own: every file of every conversation is described and nobody
     * waits on it. The provider defaults to the app's; the app's key for that provider applies.
     */
    case ATTACHMENT_DESCRIPTION_PROVIDER = 'agent_attachment_description_llm_provider';
    case ATTACHMENT_DESCRIPTION_MODEL = 'agent_attachment_description_llm_model';

    /**
     * The tools that find users, leads and people in every company of the app (`Neuron/Tools/Admin`).
     * Off by default; `1` lets the internal agents granted one run it for an app owner.
     */
    case ADMIN_TOOLS = 'turn_admin_tools_on';
}
