<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\NervousSystem;

use Baka\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\FactoryStage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\CodingChatSettingEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Services\CodingChatCheckouts;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\TaskDirectives;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesTaskForTool;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\NervousSystem\Plan\Actions\AddTaskAction;
use Kanvas\NervousSystem\Plan\DataTransferObject\Task as TaskData;
use Kanvas\NervousSystem\Plan\Enums\TaskProgressEnum;
use Kanvas\NervousSystem\Plan\Jobs\ReportTaskProgressJob;
use Kanvas\NervousSystem\Plan\Models\Task;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

/**
 * The repositories live on the factory machine, where an agent that runs in Kanvas cannot read them. This
 * puts the question to a factory agent as a read-only sub-task of the asker's task, which waits and
 * resumes with the answer through the ordinary child-outcome path.
 */
#[AgentTool(name: 'Ask Repository', category: 'nervous_system')]
class AskRepositoryTool extends Tool implements RequiresSystemAgent
{
    use HasKanvasContext;
    use ReportsToolOutcome;
    use ResolvesTaskForTool;
    use TrackByInputs;

    /**
     * The base branch, `develop` for a factory app, lacks a day of work landed and not released: a planner
     * asked about the app got an answer about the older one. The run opens on the repository's working
     * branch, which is that newest work, and only brings it up to date.
     */
    private const string NEWEST_WORK = 'Read the newest work: the checkout is on the repository\'s working branch ('
        . '`' . FactoryStage::INTEGRATION_BRANCH . '` for an app). Run `git fetch origin` and, if `origin/'
        . FactoryStage::INTEGRATION_BRANCH . '` exists, `git merge --ff-only origin/' . FactoryStage::INTEGRATION_BRANCH
        . '`. Never push.';

    protected string $name = 'ask_repository';

    protected ?string $description = 'Ask a question about a code repository (an app, a template, the API). '
        . 'The repositories are on the factory machine and you cannot read them yourself: a factory agent '
        . 'reads the repository and answers, read-only. Use it while working a '
        . 'task, whenever the task needs facts from a repository (what the template already has, which '
        . 'components or services exist, what the specs say). Every answer opens with the repository\'s '
        . 'CLAUDE.md rules and the specs that apply, by path: what you write follows them and never '
        . 'contradicts them. It reads the newest work; pass branch only when the person named a branch to '
        . 'read. Your task waits and resumes with the answer, so end your turn after asking. '
        . 'Never describe a repository you have not had answered.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'task_id',
                type: PropertyType::INTEGER,
                description: 'The task you are working, which waits for the answer.',
                required: true,
            ),
            new ToolProperty(
                name: 'repository',
                type: PropertyType::STRING,
                description: 'The repository folder, e.g. example-app.',
                required: true,
            ),
            new ToolProperty(
                name: 'question',
                type: PropertyType::STRING,
                description: 'Everything you need answered from it, in one question. Ask once per repository.',
                required: true,
            ),
            new ToolProperty(
                name: 'branch',
                type: PropertyType::STRING,
                description: 'Only the branch the person named to read (in your task or the conversation). Leave '
                    . 'it out otherwise: the read is on the newest work.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(int $task_id, string $repository, string $question, ?string $branch = null): array
    {
        $task = $this->resolveTaskOrError($task_id, "Task {$task_id} was not found. Use the id of the task you are working.");

        if (is_array($task)) {
            return $task;
        }

        if ($task->isTerminal()) {
            return $this->denied("Task {$task_id} is already {$task->status}, so nothing can wait on an answer.");
        }

        $repository = Str::trimToNull($repository);
        $question = Str::trimToNull($question);

        if ($repository === null || $question === null) {
            return $this->invalidArgs('Name the repository and ask the question.');
        }

        $reader = CodingChatSettingEnum::factoryAgentFor($this->app, $this->company, $repository);

        if ($reader === null) {
            return $this->denied(
                'This company has no factory agent, so no repository can be read.',
                guidance: 'Say plainly that the repository could not be read and why. Do not describe it.'
            );
        }

        try {
            $checkout = new CodingChatCheckouts($reader)->forTask('Repo: ' . $repository);
        } catch (ValidationException $e) {
            return $this->notFound(
                ['repository' => $repository, 'error' => $e->getMessage()],
                'Nothing was asked. Use one of the folder names listed, or say the repository does not exist.'
            );
        }

        $branch = Str::trimToNull($branch);

        if ($branch !== null && ! FactoryStage::isBaseBranch($branch) && ! self::isBranchName($branch)) {
            return $this->invalidArgs(
                '"' . $branch . '" is not a branch name. Pass the branch exactly as the person named it.'
            );
        }

        $asker = $this->contextAgent();

        if ($asker !== null) {
            $task->holdIfUnheld($asker);
        }

        $asked = $this->openQuestion($task, $checkout);

        if ($asked === null) {
            $asked = $this->ask(
                $task,
                $reader,
                $checkout,
                $question,
                $branch
            );

            ReportTaskProgressJob::tell(
                $asked,
                TaskProgressEnum::ASKED,
                sprintf(
                    '%s asked %s to read %s%s: %s',
                    $asker?->name ?? $task->agent?->name ?? 'An agent',
                    $reader->name,
                    $checkout,
                    $branch !== null ? ' on `' . $branch . '`' : '',
                    Str::limit((string) Str::of($question)->squish(), 300),
                ),
            );
        }

        return $this->ok(
            [
                'question_task_id' => $asked->getId(),
                'repository' => $checkout,
                'answered_by' => $reader->name,
            ],
            'The question is with ' . $reader->name . ' on the factory machine. End your turn now with one line '
                . 'saying you are waiting on it: task ' . $task->getId() . ' resumes with the answer. Do not mark '
                . 'it done or blocked.'
        );
    }

    /** A name the `Branch:` line carries whole: one that line would cut or refuse is not asked at all. */
    private static function isBranchName(string $branch): bool
    {
        try {
            return TaskDirectives::branch('Branch: ' . $branch) === $branch;
        } catch (ValidationException) {
            return false;
        }
    }

    /**
     * One open question per repository: a repeated turn rewords what it asks, and matching on the
     * question's text sent the factory the same two questions twice.
     */
    private function openQuestion(Task $task, string $checkout): ?Task
    {
        /** @var Task|null */
        return $task->children()
            ->open()
            ->where('title', 'like', 'Read ' . Str::escapeLike($checkout) . ':%')
            ->latest('id')
            ->first();
    }

    private function ask(
        Task $task,
        Agent $reader,
        string $checkout,
        string $question,
        ?string $branch
    ): Task {
        $onItsOwnBranch = $branch !== null && ! FactoryStage::isBaseBranch($branch);
        $question = TaskDirectives::neutralize($question);
        $asking = TaskDirectives::neutralize($task->title);

        $child = new AddTaskAction(
            $task->plan,
            new TaskData(
                plan: $task->plan,
                title: Str::limit('Read ' . $checkout . ': ' . $question, 120),
                sequence: (int) $task->sequence,
                description: implode("\n\n", [
                    'Repo: ' . $checkout . ($onItsOwnBranch ? "\nBranch: " . $branch : ''),
                    TaskDirectives::QUESTION_OPENING . $task->getId() . ' ("' . $asking . '"):',
                    $question,
                    $branch === null
                        ? self::NEWEST_WORK
                        : 'Read `' . $branch . '`, the branch the person named. '
                            . FactoryStage::namedBranchStep($branch),
                    'Answer it from the repository itself: read CLAUDE.md, specs/README.md and every spec that '
                        . 'covers what the question touches first, then the code. Open your answer with those rules: '
                        . 'each CLAUDE.md rule and spec (by path) that applies, with what it requires, because '
                        . 'whoever asked plans from your answer and cannot read them. Then answer the question. Give '
                        . 'the file path for every finding, and say plainly what you looked for and did not find. '
                        . 'Read-only: change nothing, no commits, no push, no pull request.',
                ]),
                parentTask: $task,
            ),
        )->execute();

        $child->handTo($reader);

        return $child;
    }
}
