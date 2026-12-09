<?php

declare(strict_types=1);

namespace App\GraphQL\Intelligence\Queries\AgentRuntime;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Services\ProjectFactoryRuns;
use Kanvas\NervousSystem\Project\Models\Project;

class ProjectFactoryRunsQuery
{
    use ResolvesActingContext;

    /**
     * @param array<string, mixed> $args
     * @return array{is_factory: bool, live: list<array<string, mixed>>, finished_today: list<array<string, mixed>>}
     */
    public function __invoke(mixed $root, array $args): array
    {
        $ctx = $this->actingContext();

        /** @var Project $project */
        $project = Project::getByIdFromCompanyApp((int) $args['project_id'], $ctx->company, $ctx->app);
        $runs = new ProjectFactoryRuns($project);

        if (! $runs->isFactory()) {
            return ['is_factory' => false, 'live' => [], 'finished_today' => []];
        }

        $present = static fn (AgentTaskSession $run): array => ProjectFactoryRuns::present($run);

        return [
            'is_factory' => true,
            'live' => $runs->live()->map($present)->values()->all(),
            'finished_today' => $runs->finishedToday()->map($present)->values()->all(),
        ];
    }
}
