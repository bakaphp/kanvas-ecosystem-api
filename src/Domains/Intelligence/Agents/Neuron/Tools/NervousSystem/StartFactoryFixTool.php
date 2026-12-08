<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem;

use Baka\Support\Str;
use Illuminate\Support\Collection;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\ContinueFactoryFixAction;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\FactoryStage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryEnvironmentEnum;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\StartsFactoryStage;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesProjectForTool;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Project\Models\Project;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

#[AgentTool(name: 'Start Factory Fix', category: 'nervous_system')]
class StartFactoryFixTool extends Tool implements RequiresSystemAgent
{
    use HasKanvasContext;
    use ReportsToolOutcome;
    use ResolvesProjectForTool;
    use StartsFactoryStage;
    use TrackByInputs;

    protected string $name = 'start_factory_fix';

    protected ?string $description = 'Have the builder change an app\'s code on the factory Mac when no ticket of the '
        . 'approved plan covers it: fix a bug, change a value or a setting in the code, add something small the '
        . 'person asked for. The builder makes the change on a branch of its own, tests it on iOS and Android and '
        . 'lands it on the app\'s factory/integration branch; you are woken with its report. This is how code gets '
        . 'written: you never write code yourself, so "code it", "fix it", "change it" or "do it" about an app is '
        . 'this call, made right away without asking, never a search for a coding tool or another agent. Put '
        . 'everything the builder needs in request: the person\'s words, the exact values they gave, and what an '
        . 'earlier task already found. The same ask made again is never a second fix: while the app has fixes '
        . 'open, this lists them first, and you either continue the one it is (continues_plan_id) or say it is a '
        . 'different change (new_change).';

    public function __construct(
        private readonly ?Session $session = null,
    ) {
    }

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
                description: 'The app\'s project: the one this conversation works on.',
                required: true,
            ),
            new ToolProperty(
                name: 'environment',
                type: PropertyType::STRING,
                description: FactoryEnvironmentEnum::TOOL_ARGUMENT,
                required: false,
            ),
            new ToolProperty(
                name: 'repository',
                type: PropertyType::STRING,
                description: 'Only when the project does not know its app\'s repository yet (the first stage of an app): the '
                    . 'app\'s repository name on the factory Mac, e.g. example-app. Leave it out after that; the '
                    . 'project remembers it.',
                required: false,
            ),
            new ToolProperty(
                name: 'short_name',
                type: PropertyType::STRING,
                description: 'A few words naming the change, e.g. "reader agent id". It names the branch.',
                required: true,
            ),
            new ToolProperty(
                name: 'request',
                type: PropertyType::STRING,
                description: 'What to change, in the person\'s words, with every value they gave and what is '
                    . 'already known about it.',
                required: true,
            ),
            new ToolProperty(
                name: 'continues_plan_id',
                type: PropertyType::INTEGER,
                description: 'Only after this tool listed the app\'s open fixes: the plan id of the one the person is '
                    . 'asking for again. One still at work is left running; a blocked one goes back to the builder '
                    . 'with their words. Nothing new is opened.',
                required: false,
            ),
            new ToolProperty(
                name: 'new_change',
                type: PropertyType::BOOLEAN,
                description: 'Only after this tool listed the app\'s open fixes: true when none of them is what the '
                    . 'person asks now, so a separate fix is opened.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        int $project_id,
        string $short_name,
        string $request,
        ?string $environment = null,
        ?string $repository = null,
        ?int $continues_plan_id = null,
        ?bool $new_change = null
    ): array {
        $environment = $this->environmentOrError($environment);

        if (is_array($environment)) {
            return $environment;
        }

        $project = $this->resolveProjectOrError($project_id);

        if (is_array($project)) {
            return $project;
        }

        $open = $this->openFixesOf($project);

        // A model fills an optional id it means to leave out with 0, next to new_change: true; taken as a
        // plan id, every call was refused and the same call repeated until the turn's budget ran out.
        if ($continues_plan_id !== null && $continues_plan_id > 0) {
            return $this->continueFix(
                $open,
                $continues_plan_id,
                $request,
                $environment
            );
        }

        if ($open->isNotEmpty() && $new_change !== true) {
            return $this->noop(
                ['open_fixes' => $open->map(fn (Plan $plan): array => $this->describe($plan))->values()->all()],
                guidance: 'Nothing was started: this app already has the fixes above open. If what the person asks '
                    . 'now is one of them, the same change asked again or in other words, call start_factory_fix '
                    . 'again with continues_plan_id: one at work keeps running and you tell the person it is already '
                    . 'being worked on and where it stands; a blocked one goes back to the builder. Only when it is a '
                    . 'different change, call it again with new_change: true.'
            );
        }

        return $this->startStage(
            $project_id,
            $repository,
            fn (Project $project, string $repository): FactoryStage => FactoryStage::fix(
                $project,
                $repository,
                $short_name,
                $request,
                $environment
            ),
            $environment,
        );
    }

    /**
     * @return Collection<int, Plan>
     */
    private function openFixesOf(Project $project): Collection
    {
        return Plan::query()
            ->where('project_id', $project->getId())
            ->where('title', 'like', FactoryStage::FIX_TITLE . '%')
            ->open()
            ->notDeleted()
            ->orderBy('id')
            ->get();
    }

    /**
     * @param Collection<int, Plan> $open
     *
     * @return array<string, mixed>
     */
    private function continueFix(
        Collection $open,
        int $planId,
        string $request,
        FactoryEnvironmentEnum $environment
    ): array {
        $plan = $open->first(fn (Plan $plan): bool => $plan->getId() === $planId);
        $orchestrator = $this->contextAgent();

        if (! $plan instanceof Plan) {
            return $this->invalidArgs(
                'Plan ' . $planId . ' is not an open fix of this app.',
                ['open_fixes' => $open->map(fn (Plan $plan): array => $this->describe($plan))->values()->all()],
                guidance: 'Nothing was started. Use one of the open fixes listed, or new_change: true for a '
                    . 'different change.'
            );
        }

        if ($orchestrator === null) {
            return $this->denied('Only an agent can continue a factory fix.');
        }

        $action = new ContinueFactoryFixAction(
            $plan,
            $request,
            $environment,
            $orchestrator
        );
        $action->execute();
        $payload = $this->describe($plan->refresh());

        if ($action->sentBack()) {
            return $this->ok(
                $payload + ['sent_back' => true],
                'Nothing new was opened: this fix went back to the builder on its own branch, with the person\'s '
                    . 'words added. Tell them in one line that their earlier request is running again.'
            );
        }

        return $this->noop(
            $payload,
            guidance: $action->atWork()
                ? 'Nothing was started or changed: this fix is already being worked on. Tell the person so, and '
                    . 'where it stands; you are woken when it finishes.'
                : 'Nothing was started or changed: this fix has finished. Tell the person its outcome. If they want '
                    . 'something more on top of it, that is a new change: new_change: true.'
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(Plan $plan): array
    {
        return [
            'plan_id' => $plan->getId(),
            'title' => $plan->title,
            'status' => $plan->status,
            'steps' => $plan->tasks()
                ->whereNull('parent_task_id')
                ->orderBy('sequence')
                ->get()
                ->map(fn (Task $step): array => array_filter([
                    'title' => $step->title,
                    'status' => $step->status,
                    'blocked_reason' => Str::limit((string) $step->blocked_reason, 300),
                ]))
                ->all(),
        ];
    }
}
