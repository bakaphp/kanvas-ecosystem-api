<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem;

use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\FactoryCost;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\FactoryCostEstimate;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryJobSizeEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Services\FactoryCostService;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesProjectForTool;
use Kanvas\Intelligence\Agents\Services\ModelPricingCalculator;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\NervousSystem\Project\Models\Project;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

/**
 * The person asks what an app has cost and will cost; the answer is the Mac's runs only (design, logic, the
 * backend reads), priced the moment it is asked, and an estimate read off the tickets that already landed.
 */
#[AgentTool(name: 'Factory Cost', category: 'nervous_system')]
class FactoryCostTool extends Tool implements RequiresSystemAgent
{
    use HasKanvasContext;
    use ReportsToolOutcome;
    use ResolvesProjectForTool;
    use TrackByInputs;

    private const int WORK_LISTED = 30;

    protected string $name = 'factory_cost';

    protected ?string $description = 'What an app\'s work on the factory Mac has cost so far and what it should cost: '
        . 'the tokens and dollars of every run on the Mac for the project (designer, builder and the backend '
        . 'questions they answer), counted now at the model\'s rate, each ticket and fix with its own, and, given the '
        . 'job sizes of tickets still to build, their estimate from the tickets of the same size that already landed '
        . 'and the projected total. Kanvas agents (orchestrator, research, planning) are never counted. Use it for '
        . '"how much has it cost", "how much will it cost", a ticket\'s cost estimate, and the plan total at plan '
        . 'approval.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'project_id',
                type: PropertyType::INTEGER,
                description: 'The app\'s factory project.',
                required: true,
            ),
            new ToolProperty(
                name: 'job_sizes',
                type: PropertyType::STRING,
                description: 'Optional: the job sizes of the tickets to estimate, in plan order, comma separated, e.g. '
                    . '"M, L, S" (' . FactoryJobSizeEnum::names() . ').',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(int $project_id, ?string $job_sizes = null): array
    {
        $project = $this->resolveProjectOrError($project_id);

        if (is_array($project)) {
            return $this->notFound($project);
        }

        ['sizes' => $sizes, 'unknown' => $unknown] = FactoryJobSizeEnum::listFrom($job_sizes);

        if ($unknown !== []) {
            return $this->invalidArgs(
                'Not job sizes: ' . implode(', ', $unknown) . '. Use ' . FactoryJobSizeEnum::names() . '.',
                guidance: 'Call again with the sizes the plan gives its tickets.'
            );
        }

        $costs = new FactoryCostService();
        $spent = $costs->ofProject($project);
        $payload = [
            'spent' => $this->spent($costs, $project, $spent),
            'price' => $this->price($costs, $project),
        ];

        if ($sizes !== []) {
            $estimate = $this->estimate($costs, $project, $sizes);
            $payload['estimate'] = $estimate;

            if ($estimate['usd'] !== null) {
                $payload['projected_total_usd'] = round($spent->usd + (float) $estimate['usd'], 2);
            }
        }

        return $this->ok(
            $payload,
            'Spent is counted now, each run at its day\'s rate; the estimate uses today\'s rate. Say both in '
                . 'dollars and tokens, and say "uncalibrated" when the estimate says so.'
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function spent(FactoryCostService $costs, Project $project, FactoryCost $spent): array
    {
        $work = array_map(function (array $row): array {
            $estimate = FactoryCostService::storedEstimate($row['stage']);

            return array_filter([
                'plan_id' => $row['stage']->getId(),
                'title' => $row['stage']->title,
                'cost' => $row['cost']->line(),
                'usd' => round($row['cost']->usd, 4),
                'estimate_usd' => $estimate['total_usd'] ?? null,
            ], fn (mixed $value): bool => $value !== null);
        }, array_slice($costs->byStage($project), 0, self::WORK_LISTED));

        return array_filter([
            'total' => $spent->line(),
            'usd' => round($spent->usd, 4),
            'tokens' => $spent->tokens(),
            'runs' => $spent->runs,
            'runs_without_a_price' => $spent->unpricedRuns ?: null,
            'by_work' => $work,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function price(FactoryCostService $costs, Project $project): ?array
    {
        $latest = $costs->latestRunOf($project);

        if ($latest === null) {
            return null;
        }

        $pricing = new ModelPricingCalculator()->currentPricingFor($latest->provider, $latest->model);

        if ($pricing === null) {
            return [
                'model' => $latest->model,
                'note' => 'No rate is known for this model yet, so its runs count $0 until the next price sync.',
            ];
        }

        return [
            'model' => $latest->model,
            'per_million_usd' => array_filter([
                'input' => (float) $pricing->input_per_million,
                'output' => (float) $pricing->output_per_million,
                'cache_read' => $pricing->cache_read_per_million !== null
                    ? (float) $pricing->cache_read_per_million
                    : null,
            ], fn (?float $value): bool => $value !== null),
            'rate_since' => $pricing->effective_from->toDateString(),
        ];
    }

    /**
     * @param list<FactoryJobSizeEnum> $sizes
     *
     * @return array<string, mixed>
     */
    private function estimate(FactoryCostService $costs, Project $project, array $sizes): array
    {
        $bySize = [];
        $tickets = [];
        $total = new FactoryCost();
        $known = true;

        foreach ($sizes as $index => $size) {
            $estimate = $bySize[$size->value] ??= $costs->estimate($project, $size);

            if (! $estimate instanceof FactoryCostEstimate) {
                $known = false;
                $tickets[] = ['ticket' => $index + 1, 'job_size' => $size->value, 'estimate' => 'no landed ticket yet'];

                continue;
            }

            $total = $total->plus($estimate->total());
            $tickets[] = [
                'ticket' => $index + 1,
                'job_size' => $size->value,
                'estimate' => $estimate->line(),
                'usd' => round($estimate->total()->usd, 4),
                'based_on' => $estimate->samples . ' landed ticket(s)'
                    . ($estimate->fromOtherSizes ? ' of other sizes' : ' of this size'),
            ];
        }

        return $known
            ? ['tickets' => $tickets, 'total' => $total->line(), 'usd' => round($total->usd, 4)]
            : [
                'tickets' => $tickets,
                'usd' => null,
                'note' => 'No ticket has landed yet to estimate from; the first tickets build the baseline.',
            ];
    }
}
