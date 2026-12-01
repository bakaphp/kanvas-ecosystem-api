<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Enums;

use Laravel\Ai\Enums\Lab;

enum AgentLlmProviderEnum: string
{
    case GEMINI = 'gemini';
    case ANTHROPIC = 'anthropic';
    case OPENAI = 'openai';
    case OPENAI_LIKE = 'openai_like';
    case MISTRAL = 'mistral';
    case DEEPSEEK = 'deepseek';
    case XAI = 'xai';
    case OLLAMA = 'ollama';
    case BEDROCK = 'bedrock';

    /** The same provider in laravel/ai; OPENAI_LIKE is its OpenAICompatible driver. */
    public function lab(): Lab
    {
        return match ($this) {
            self::GEMINI => Lab::Gemini,
            self::ANTHROPIC => Lab::Anthropic,
            self::OPENAI => Lab::OpenAI,
            self::OPENAI_LIKE => Lab::OpenAICompatible,
            self::MISTRAL => Lab::Mistral,
            self::DEEPSEEK => Lab::DeepSeek,
            self::XAI => Lab::xAI,
            self::OLLAMA => Lab::Ollama,
            self::BEDROCK => Lab::Bedrock,
        };
    }
}
