<?php

declare(strict_types=1);

namespace App\GraphQL\Intelligence\Mutations\AgentRuntime;

use App\GraphQL\Concerns\ResolvesActingContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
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

        /** @var AgentTaskSession $run */
        $run = AgentTaskSession::query()
            ->fromApp($ctx->app)
            ->fromCompany($ctx->company)
            ->notDeleted()
            ->whereKey((int) $args['id'])
            ->first() ?? throw new ModelNotFoundException('Factory run not found.');

        return ProjectFactoryRuns::present(new StopFactoryRunAction($run, $ctx->user)->execute());
    }
}
