<?php

declare(strict_types=1);

namespace Tests\Intelligence\Concerns;

use Kanvas\Intelligence\Agents\Support\KanvasLlm;
use Laravel\Ai\AnonymousAgent;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\StructuredAnonymousAgent;

trait AssertsPromptedOnLlm
{
    /**
     * @param class-string<AnonymousAgent|StructuredAnonymousAgent> $fakedAgent
     */
    protected function assertPromptedOn(string $fakedAgent, KanvasLlm $llm): void
    {
        $provider = $llm->provider();
        $name = $provider instanceof Lab ? $provider->value : $provider;

        $fakedAgent::assertPrompted(
            fn (AgentPrompt $prompt): bool => $prompt->provider()->name() === $name && $prompt->model === $llm->model
        );
    }
}
