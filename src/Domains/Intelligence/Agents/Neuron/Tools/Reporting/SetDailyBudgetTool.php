<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Reporting;

use Baka\Support\Str;
use Illuminate\Support\Number;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Budget\Actions\SetDailyBudgetAction;
use Kanvas\Intelligence\Agents\Contracts\RequiresPersonPresent;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\GuardsAdminForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesPositionAndDepartmentForTool;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

/** Needs a person present: on a turn an agent starts, it would be raising the budget that limits it. */
#[AgentTool(name: 'Set Agent Daily Budget', category: 'reporting')]
class SetDailyBudgetTool extends Tool implements RequiresPersonPresent, RequiresSystemAgent
{
    use GuardsAdminForTool;
    use HasKanvasContext;
    use ReportsToolOutcome;
    use ResolvesPositionAndDepartmentForTool;
    use TrackByInputs;

    protected string $name = 'set_agent_daily_budget';

    protected ?string $description = 'Set, change or remove how many dollars a day this company\'s AI agents may spend, '
        . 'for the whole company or for one HR department. Only when an administrator in this conversation asks for '
        . 'it with the amount.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'amount',
                type: PropertyType::NUMBER,
                description: 'Dollars a day, more than zero. Omit it only when remove is true.',
                required: false,
            ),
            new ToolProperty(
                name: 'department',
                type: PropertyType::STRING,
                description: 'Exact name of the HR department. Omit for the whole company.',
                required: false,
            ),
            new ToolProperty(
                name: 'remove',
                type: PropertyType::BOOLEAN,
                description: 'True to remove the budget, so there is no limit.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(int|float|null $amount = null, ?string $department = null, ?bool $remove = null): array
    {
        if ($refused = $this->requireRequestingAdminOrError()) {
            return $this->denied((string) $refused['message']);
        }

        if (($amount === null) !== ($remove === true)) {
            return $this->invalidArgs('Give the amount in dollars, or remove = true, not both.');
        }

        $name = Str::trimToNull($department);
        $target = $this->findDepartmentByName($name);

        if ($name !== null && $target === null) {
            return $this->notFound(['success' => false, 'error' => sprintf('No HR department is named "%s".', $name)]);
        }

        try {
            new SetDailyBudgetAction(
                app: $this->app,
                company: $this->company,
                setBy: $this->requestingUser,
                amount: $amount !== null ? (float) $amount : null,
                department: $target,
            )->execute();
        } catch (ValidationException $e) {
            return $this->invalidArgs($e->getMessage());
        }

        return $this->ok([
            'budget_for' => $target->name ?? $this->company->name,
            'daily_budget' => $amount !== null ? Number::currency($amount, 'USD') : 'no limit',
        ], guidance: 'It warns at 80% and at 100%. Nothing is stopped yet when it is used up.');
    }
}
