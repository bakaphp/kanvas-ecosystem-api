<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem;

use Baka\Support\Str;
use Illuminate\Support\Collection;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\ContinueFactoryStageAction;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\FactoryStage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryChangeKindEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryEnvironmentEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryProjectSettingEnum;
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

    protected ?string $description = 'Change an app on the factory Mac when no ticket of the approved plan covers '
        . 'it and it is not a new feature: a new feature (a screen, data, a flow, an AI behaviour the app does not '
        . 'have) is never a change, it is an improvement ticket the Mobile Planning Agent writes, the person '
        . 'approves and start_factory_ticket runs. Say what kind of change it is, which decides who works it: a '
        . 'fix (something broken or wrong), a design change (a new look, redesign or layout of '
        . 'a screen or the app: the designer does it alone, and the builder only adds the logic when the design '
        . 'needs some, which you say with needs_logic) or a refactor (the code '
        . 'reorganized, nothing a person sees changes). It is made on a branch of its own, tested on iOS and '
        . 'Android and landed on the app\'s factory/integration branch; you are woken with its report. This is how '
        . 'code gets written: you never write code yourself, so "code it", "fix it", "change it", "redesign it" or '
        . '"do it" about an app is this call, made right away without asking, never a search for a coding tool or '
        . 'another agent. Put everything needed in request: the person\'s words, the exact values they gave, and '
        . 'what an earlier task already found. The same ask made again is never a second change: while the app has '
        . 'changes open, this lists them first, and you either continue the one it is (continues_plan_id) or say '
        . 'it is a different change (new_change).';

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
                description: FactoryProjectSettingEnum::REPOSITORY_ARGUMENT,
                required: false,
            ),
            new ToolProperty(
                name: 'kind',
                type: PropertyType::STRING,
                description: FactoryChangeKindEnum::TOOL_ARGUMENT,
                required: true,
            ),
            new ToolProperty(
                name: 'needs_logic',
                type: PropertyType::BOOLEAN,
                description: 'Only with kind design: true when the new design also needs logic changed (an endpoint, '
                    . 'a service, data the app does not load yet, a new sign-in method): the designer designs it, then '
                    . 'the builder adds only that logic. Leave it out for a change of look only, which the designer '
                    . 'does alone, start to finish.',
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
                description: 'Only after this tool listed the app\'s open changes: the plan id of the one the person '
                    . 'is asking for again. One still at work is left running; a blocked one goes back to the factory '
                    . 'with their words. Nothing new is opened.',
                required: false,
            ),
            new ToolProperty(
                name: 'new_change',
                type: PropertyType::BOOLEAN,
                description: 'Only after this tool listed the app\'s open changes: true when none of them is what the '
                    . 'person asks now, so a separate change is opened.',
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
        ?string $kind = null,
        ?string $environment = null,
        ?string $repository = null,
        ?int $continues_plan_id = null,
        ?bool $new_change = null,
        ?bool $needs_logic = null
    ): array {
        $environment = $this->environmentOrError($environment);

        if (is_array($environment)) {
            return $environment;
        }

        $project = $this->resolveProjectOrError($project_id);

        if (is_array($project)) {
            return $project;
        }

        $open = $this->openChangesOf($project);

        // A model fills an optional id it means to leave out with 0, next to new_change: true: that is no plan.
        if (($continues_plan_id ?? 0) > 0) {
            return $this->continueChange(
                $open,
                $continues_plan_id,
                $request,
                $environment
            );
        }

        if ($open->isNotEmpty() && $new_change !== true) {
            return $this->noop(
                ['open_changes' => $open->map(fn (Plan $plan): array => $this->describe($plan))->values()->all()],
                guidance: 'Nothing was started: this app already has the changes above open. If what the person asks '
                    . 'now is one of them, the same change asked again or in other words, call start_factory_fix '
                    . 'again with continues_plan_id: one at work keeps running and you tell the person it is already '
                    . 'being worked on and where it stands; a blocked one goes back to the factory. Only when it is a '
                    . 'different change, call it again with new_change: true.'
            );
        }

        // Only a new change needs its kind: a continued one already has its steps.
        $changeKind = FactoryChangeKindEnum::fromAsked($kind);

        if ($changeKind === FactoryChangeKindEnum::FEATURE) {
            return $this->denied(
                'A new feature is not a change: nothing was started.',
                guidance: 'Follow the factory workflow: give the Mobile Planning Agent a task to write it as an '
                    . 'improvement ticket of this app (its screens and states, the Kanvas data each reads, any AI '
                    . 'agents it calls, what the backend lacks), with the person\'s exact words and every value they '
                    . 'gave. Show the person the ticket for their yes, then start it with start_factory_ticket: the '
                    . 'designer designs it and the builder builds its logic. Tell the person that is what happens now.'
            );
        }

        if ($changeKind === null) {
            return $this->invalidArgs(
                'kind must be one of fix, design or refactor; a new feature is a ticket, not a change.',
                guidance: 'Nothing was started. Call again with the kind that matches what the person wants.'
            );
        }

        return $this->startStage(
            $project_id,
            $repository,
            fn (Project $project, string $repository): FactoryStage => FactoryStage::change(
                $project,
                $repository,
                $short_name,
                $request,
                $environment,
                $changeKind,
                $needs_logic === true
            ),
            $environment,
        );
    }

    /**
     * @return Collection<int, Plan>
     */
    private function openChangesOf(Project $project): Collection
    {
        return Plan::query()
            ->where('project_id', $project->getId())
            ->where(function ($query): void {
                foreach (FactoryChangeKindEnum::cases() as $kind) {
                    $query->orWhere('title', 'like', $kind->title() . '%');
                }
            })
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
    private function continueChange(
        Collection $open,
        int $planId,
        string $request,
        FactoryEnvironmentEnum $environment
    ): array {
        $plan = $open->first(fn (Plan $plan): bool => $plan->getId() === $planId);
        $orchestrator = $this->contextAgent();

        if (! $plan instanceof Plan) {
            return $this->invalidArgs(
                'Plan ' . $planId . ' is not an open change of this app.',
                ['open_changes' => $open->map(fn (Plan $plan): array => $this->describe($plan))->values()->all()],
                guidance: 'Nothing was started. Use one of the open changes listed, or new_change: true for a '
                    . 'different change.'
            );
        }

        if ($orchestrator === null) {
            return $this->denied('Only an agent can continue a factory change.');
        }

        $action = new ContinueFactoryStageAction(
            $plan,
            $request,
            $orchestrator,
            environment: $environment,
        );
        try {
            $action->execute();
        } catch (ValidationException $e) {
            return $this->invalidArgs($e->getMessage(), guidance: 'Nothing was changed. Tell the person why.');
        }

        $payload = $this->describe($plan->refresh());

        if ($action->sentBack()) {
            return $this->ok(
                $payload + ['sent_back' => true],
                'Nothing new was opened: this change went back to the factory on its own branch, with the person\'s '
                    . 'words added. Tell them in one line that their earlier request is running again.'
            );
        }

        return $this->noop(
            $payload,
            guidance: $action->atWork()
                ? 'Nothing was started or changed: this change is already being worked on. Tell the person so, and '
                    . 'where it stands; you are woken when it finishes.'
                : 'Nothing was started or changed: this change has finished. Tell the person its outcome. If they '
                    . 'want something more on top of it, that is a new change: new_change: true.'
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
            'kind' => FactoryChangeKindEnum::fromTitle((string) $plan->title)?->value,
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
