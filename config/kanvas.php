<?php

use Kanvas\Companies\Enums\ConfigurationEnum;

return [
    'audited_company_settings' => [
        ConfigurationEnum::SPECIAL_DAYS->value,
    ],
    'application' => [ //@todo migration to app
        'routes' => [
            'prefix' => 'v1',
            'middleware' => ['api'],
        ],
    ],
    'app' => [
        'id' => env('KANVAS_APP_ID'),
        'frontend_url' => env('KANVAS_FRONTEND_URL'),
        'console_url' => env('KANVAS_CONSOLE_URL'),
        'google' => [
            'google_play_credentials_json' => env('GOOGLE_PLAY_CREDENTIALS'),
        ],
    ],
    'ai_operations' => [
        // The day the AI-booking stamp and handoff reasons were first recorded. Earlier ranges are
        // reported as not recorded, never as zero. Set to the release date.
        'recorded_from' => env('AI_OPERATIONS_RECORDED_FROM', '2026-12-15'),
    ],
    'app_key' => [
        // Default for apps without the `app_key_enforce_user_match` setting. When off, a request carrying
        // an app key plus another user's token is allowed through. Temporary: public apps forward
        // the end-user token on their admin client. Flip per app as they stop, then flip the default.
        'enforce_user_match' => env('APP_KEY_ENFORCE_USER_MATCH', false),
        // The API answers with the last characters of a key only. Turn on for a client that still reads
        // its key from the API instead of asking for an access token.
        'secret_readable' => env('APP_KEY_SECRET_READABLE', false),
        'access_token_seconds' => (int) env('APP_KEY_ACCESS_TOKEN_SECONDS', 3600),
    ],
    'jwt' => [
        'secretKey' => env('APP_JWT_TOKEN'),
        'payload' => [
            'exp' => env('APP_JWT_SESSION_EXPIRATION', 2628000),
            'refresh_exp' => env('APP_JWT_REFRESH_EXPIRATION', 3028000),
            'iss' => 'phalcon-jwt-auth',
        ],
    ],
    'logger' => [
        'max_log_batch_size' => env('MAX_LOG_BATCH_SIZE', 10),
    ],
    'puppeteer' => [
        'url' => env('PUPPETEER_API_URL', 'http://puppeteer:3000'),
        'storage_folder' => env('PUPPETEER_STORAGE_FOLDER', 'pdf'),
    ],
    'ipinfo' => [
        'token' => env('IPINFO_API_KEY'),
    ],
    'trusted_proxy_hops' => env('TRUSTED_PROXY_HOPS', 0),
    'ratelimit' => [
        'enabled' => env('API_RATE_LIMIT_ENABLED', true),
        'max_attempts' => env('API_RATE_LIMIT_MAX_ATTEMPTS', 250),
        'decay_minutes' => env('API_RATE_LIMIT_DECAY_MINUTES', 1),
    ],
    'signup_anomaly' => [
        'alert_emails' => env('SIGNUP_ANOMALY_ALERT_EMAILS'),
        'sentry_enabled' => env('SIGNUP_ABUSE_SENTRY_ENABLED', true),
    ],
    // Who hears that an agent was asked for something the platform cannot do yet. Platform-wide,
    // because the roadmap is ours; the `capability_gap_alert_emails` app setting replaces it per app.
    'capability_gap' => [
        'alert_emails' => env('CAPABILITY_GAP_ALERT_EMAILS'),
    ],
    // External voice runtime (Pipecat / Cloud Run). A single deployment serves
    // every app, so these are the global default; a per-app setting
    // (kanvas-intelligence-voice-runtime-*) still overrides when present.
    'voice_runtime' => [
        'url' => env('VOICE_RUNTIME_URL'),
        'api_token' => env('VOICE_RUNTIME_API_TOKEN'),
        // Global default for cross-app voice-agent resolution when an app has no
        // per-app VOICE_RUNTIME_CROSS_APP setting. Set true to let the shared
        // single runtime resolve agents in every app via one env var. SECURITY:
        // this makes every app-key a cross-tenant reader — leave false for
        // multi-key/tenant-scoped deployments.
        'cross_app' => env('VOICE_RUNTIME_CROSS_APP', false),
        // ElevenLabs voice for agents that don't pick one; the admin pre-fills it.
        'default_voice_id' => env('VOICE_DEFAULT_VOICE_ID'),
    ],
    'agents' => [
        // Cost ceiling on replayed chat history, applied after the model-ceiling sizing. The history is
        // re-sent on every tool-loop step, so a wide window multiplies input spend per turn.
        'max_history_tokens' => (int) env('AGENT_MAX_HISTORY_TOKENS', 50_000),
        // A turn at or over this many milliseconds logs where its time went ('Slow agent turn'). 0 turns it off.
        'slow_turn_log_ms' => (int) env('AGENT_SLOW_TURN_LOG_MS', 30_000),
        // A successful provider HTTP attempt at or over this many milliseconds is logged; 0 turns that off.
        // Failed attempts are always logged.
        'slow_llm_call_log_ms' => (int) env('AGENT_SLOW_LLM_CALL_LOG_MS', 30_000),
        // A new app with no Gemini key of its own runs on the platform GEMINI_API_KEY for this many
        // days after creation, on this model. 0 turns the trial off.
        'trial_llm_days' => (int) env('AGENT_TRIAL_LLM_DAYS', 14),
        'trial_llm_model' => env('AGENT_TRIAL_LLM_MODEL', 'gemini-3.8-flash'),
    ],
];
