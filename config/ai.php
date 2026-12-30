<?php

use Kanvas\Intelligence\Agents\Services\BedrockClientService;

return [
    /*
    |--------------------------------------------------------------------------
    | Default AI Provider Names
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the AI providers below should be the
    | default for AI operations when no explicit provider is provided
    | for the operation. This should be any provider defined below.
    |
    */

    // Also what an agent runs on when its app names no provider (AgentProviderService::defaultProvider()).
    // Images, audio and transcription stay on Gemini: Bedrock does not do them for us.
    'default' => env('AI_DEFAULT_PROVIDER', 'bedrock'),
    'default_for_images' => 'gemini',
    'default_for_audio' => 'gemini',
    'default_for_transcription' => 'gemini',
    'default_for_embeddings' => 'openai',
    'default_for_reranking' => 'cohere',

    /*
    |--------------------------------------------------------------------------
    | Caching
    |--------------------------------------------------------------------------
    |
    | Below you may configure caching strategies for AI related operations
    | such as embedding generation. You are free to adjust these values
    | based on your application's available caching stores and needs.
    |
    */

    'caching' => [
        'embeddings' => [
            // Enabled so re-indexing unchanged knowledge chunks (the attach-file
            // activity re-embeds all of an agent's files on every attach) hits the
            // cache instead of paying the embedding API again. Cache key includes
            // model + input, so switching embedding models never returns stale vectors.
            'cache' => env('AI_EMBEDDINGS_CACHE', true),
            // Redis (not the default 'database' store, which needs a `cache` table that
            // isn't guaranteed to exist) so the embedding cache is shared across web +
            // queue workers and survives without extra migration.
            'store' => env('AI_EMBEDDINGS_CACHE_STORE', 'redis'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | AI Providers
    |--------------------------------------------------------------------------
    |
    | Below are each of your AI providers defined for this application. Each
    | represents an AI provider and API key combination which can be used
    | to perform tasks like text, image, and audio creation via agents.
    |
    */

    'providers' => [
        'anthropic' => [
            'driver' => 'anthropic',
            'key' => env('ANTHROPIC_API_KEY'),
            'url' => env('ANTHROPIC_URL', 'https://api.anthropic.com/v1'),
            // laravel/ai 0.9 defaults Anthropic structured output to the native
            // output_config.format API; keep the pre-0.9 synthetic-tool behavior.
            'use_native_structured_output' => env('ANTHROPIC_USE_NATIVE_STRUCTURED_OUTPUT', false),
        ],

        'azure' => [
            'driver' => 'azure',
            'key' => env('AZURE_OPENAI_API_KEY'),
            'url' => env('AZURE_OPENAI_URL'),
            'api_version' => env('AZURE_OPENAI_API_VERSION', '2025-04-01-preview'),
            'deployment' => env('AZURE_OPENAI_DEPLOYMENT', 'gpt-4o'),
            'embedding_deployment' => env('AZURE_OPENAI_EMBEDDING_DEPLOYMENT', 'text-embedding-3-small'),
        ],

        // Agents reach Bedrock on the app's own key (ConfigurationEnum::BEDROCK_KEY) when it has one,
        // and on this platform key otherwise.
        'bedrock' => [
            'driver' => 'bedrock',
            'region' => env('AWS_BEDROCK_REGION', BedrockClientService::DEFAULT_REGION),
            'key' => env('AWS_BEARER_TOKEN_BEDROCK'),
            'use_default_credential_provider' => false,
            'models' => [
                'text' => [
                    'default' => env('AWS_BEDROCK_TEXT_MODEL', BedrockClientService::DEFAULT_MODEL),
                    // What a Bedrock agent fails over to when its own model errors, unless the app
                    // names another provider (ConfigurationEnum::AI_FALLBACK_PROVIDER).
                    'fallback' => env('AWS_BEDROCK_FALLBACK_MODEL', BedrockClientService::DEFAULT_FALLBACK_MODEL),
                ],
            ],
        ],

        'cohere' => [
            'driver' => 'cohere',
            'key' => env('COHERE_API_KEY'),
        ],

        'deepseek' => [
            'driver' => 'deepseek',
            'key' => env('DEEPSEEK_API_KEY'),
            'url' => env('DEEPSEEK_URL', 'https://api.deepseek.com'),
        ],

        'eleven' => [
            'driver' => 'eleven',
            'key' => env('ELEVENLABS_API_KEY'),
        ],

        'gemini' => [
            'driver' => 'gemini',
            'key' => env('GEMINI_API_KEY'),
        ],

        'groq' => [
            'driver' => 'groq',
            'key' => env('GROQ_API_KEY'),
            'url' => env('GROQ_URL', 'https://api.groq.com/openai/v1'),
        ],

        'jina' => [
            'driver' => 'jina',
            'key' => env('JINA_API_KEY'),
        ],

        'mistral' => [
            'driver' => 'mistral',
            'key' => env('MISTRAL_API_KEY'),
            'url' => env('MISTRAL_URL', 'https://api.mistral.ai/v1'),
        ],

        'ollama' => [
            'driver' => 'ollama',
            'key' => env('OLLAMA_API_KEY', ''),
            'url' => env('OLLAMA_URL', 'http://localhost:11434'),
        ],

        'openai' => [
            'driver' => 'openai',
            'key' => env('OPENAI_API_KEY'),
            'url' => env('OPENAI_URL', 'https://api.openai.com/v1'),
        ],

        'openrouter' => [
            'driver' => 'openrouter',
            'key' => env('OPENROUTER_API_KEY'),
            'url' => env('OPENROUTER_URL', 'https://openrouter.ai/api/v1'),
        ],

        'voyageai' => [
            'driver' => 'voyageai',
            'key' => env('VOYAGEAI_API_KEY'),
            'url' => env('VOYAGEAI_URL', 'https://api.voyageai.com/v1'),
        ],

        'xai' => [
            'driver' => 'xai',
            'key' => env('XAI_API_KEY'),
            'url' => env('XAI_URL', 'https://api.x.ai/v1'),
        ],
    ],
];
