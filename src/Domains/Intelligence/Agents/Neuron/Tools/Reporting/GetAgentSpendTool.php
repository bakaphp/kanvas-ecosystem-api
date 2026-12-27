<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Reporting;

use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Budget\Services\DailySpendService;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\TrackByInputs;
use Throwable;

#[AgentTool(name: 'Get Agent Spend', category: 'reporting', readOnly: true)]
class GetAgentSpendTool extends Tool
{
    use HasKanvasContext;
    use ReportsToolOutcome;
    use TrackByInputs;

    protected string $name = 'get_agent_spend';

    protected ?string $description = 'How much this company\'s AI agents spent today, in dollars: the company total, '
        . 'each department and each agent, next to the daily budget when one is set. Use it for "how much did we '
        . 'spend today?" or "who spent the most?".';

    /**
     * @return array<string, mixed>
     */
    public function __invoke(): array
    {
        if ($this->isCustomerSurface()) {
            return $this->denied('Agent spend is internal and cannot be read here.');
        }

        if (! $this->hasTenantContext()) {
            return $this->tenantContextMissingError('agent spend');
        }

        try {
            $report = app(DailySpendService::class)->today($this->app, $this->company)->toReport();
        } catch (Throwable $e) {
            report($e);

            return $this->failed('Today\'s spend could not be read right now.');
        }

        return $this->ok(
            $report,
            guidance: 'Coding jobs on a subscription cost no dollars, so say how many ran. If a model has no price, '
                . 'say the real cost is higher. A budget only warns: nothing is stopped when it is used up.',
        );
    }
}
