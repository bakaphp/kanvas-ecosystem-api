<?php

declare(strict_types=1);

namespace App\GraphQL\Intelligence\Mutations\AgentRuntime;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\StopFactoryRunAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Services\ProjectFactoryRuns;

class FactoryRunMutation
{
    use ResolvesActingContext;

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function stop(mixed $root, array $args): array
    {
        $ctx = $this->actingContext();

        $run = AgentTaskSession::getByIdFromCompanyApp((int) $args['id'], $ctx->company, $ctx->app);

        return ProjectFactoryRuns::present(new StopFactoryRunAction($run, $ctx->user)->execute());
    }
}
