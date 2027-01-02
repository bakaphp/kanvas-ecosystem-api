<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Services;

use Baka\Support\Str;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Services\AgentProviderService;

use function Laravel\Ai\agent;

class LeadSummaryTextService
{
    public function generate(
        Lead $lead,
        string $instructions,
        string $context,
        ?int $timeout = null,
    ): ?string {
        $llm = AgentProviderService::llmForApp($lead->app);
        $response = agent(instructions: $instructions)->prompt(
            $context,
            provider: $llm->provider(),
            model: $llm->model,
            timeout: $timeout,
        );

        return Str::trimToNull($response->text);
    }
}
