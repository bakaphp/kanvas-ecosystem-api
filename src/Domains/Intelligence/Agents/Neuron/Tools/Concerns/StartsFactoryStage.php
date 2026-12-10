<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Concerns;

use Baka\Support\Str;
use Closure;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\StartFactoryStageAction;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\FactoryStage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryEnvironmentEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryProjectSettingEnum;
use Kanvas\Intelligence\Agents\Models\AgentConversation;
use Kanvas\Intelligence\Agents\Models\AgentConversationMessage;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Project\Models\Project;
use NeuronAI\Chat\Enums\MessageRole;

/**
 * The shared half of the factory stage tools: the host builds the stage, this puts it on the board and
 * tells the orchestrator what now runs and what it still owes the person.
 *
 * Hosts use HasKanvasContext, ResolvesProjectForTool and ReportsToolOutcome, and hold the `$session`.
 */
trait StartsFactoryStage
{
    /** "Run the app" → "dev or prod?" → "local": the word can be a couple of messages back. */
    private const int LOCAL_ASKED_WITHIN_MESSAGES = 3;

    /**
     * `$repository` may be left out once the project knows its app's repository: the first stage that names
     * one records it, so the orchestrator never has to retype the folder name right.
     *
     * @param Closure(Project, string): FactoryStage $build
     *
     * @return array<string, mixed>
     */
    protected function startStage(
        int $projectId,
        ?string $repository,
        Closure $build,
        FactoryEnvironmentEnum $environment
    ): array {
        $project = $this->resolveProjectOrError($projectId);

        if (is_array($project)) {
            return $project;
        }

        $orchestrator = $this->contextAgent();

        if ($orchestrator === null) {
            return $this->denied('Only an agent can start a factory stage.');
        }

        $repository = Str::trimToNull($repository) ?? FactoryProjectSettingEnum::repositoryFor($project);

        if ($repository === null) {
            return $this->invalidArgs(
                'This project does not know its app\'s repository yet, so pass repository (the app\'s folder '
                . 'name on the factory Mac). It is remembered for every later stage.',
                guidance: 'Nothing was started. Call it again with repository.'
            );
        }

        try {
            $action = new StartFactoryStageAction($build($project, $repository), $orchestrator, $this->session);
            $plan = $action->execute();
        } catch (ValidationException $e) {
            return $this->invalidArgs($e->getMessage(), guidance: 'Nothing was started. Fix that and call it again.');
        }

        FactoryProjectSettingEnum::rememberRepository($project, $repository);

        $steps = $plan->tasks()
            ->whereNull('parent_task_id')
            ->with('agent')
            ->orderBy('sequence')
            ->get()
            ->map(fn (Task $task): array => [
                'task_id' => $task->getId(),
                'title' => $task->title,
                'agent' => $task->agent?->name,
                'status' => $task->status,
            ])
            ->all();

        $payload = [
            'plan_id' => $plan->getId(),
            'title' => $plan->title,
            'reused' => $action->reused(),
            'steps' => $steps,
        ];

        return $this->ok(
            $payload + ['environment' => $environment->value],
            $action->reused()
                ? 'This stage is already on the board as plan ' . $plan->getId() . '. Nothing new was started: tell '
                    . 'the person where it stands.'
                : 'Started. The steps run on the factory machine in this order, already assigned: create, assign or '
                    . 'edit nothing more for them. You are woken when the last step finishes. A kickoff or a ticket '
                    . 'lands on the integration branch: start the next ticket of the approved plan without asking, '
                    . 'or start_factory_release after the last one. A fix lands there too and starts no ticket: '
                    . 'tell the person what changed. A release ends with a pull request into develop: '
                    . 'give the person its link, the one thing they review and merge.'
        );
    }

    /**
     * Which Kanvas the app talks to on the Mac: the dev or prod the person last named in this chat, until
     * they name another. Nobody named one, and the person is asked. A model left to pick ran a production
     * conversation's fix on dev.
     *
     * @return FactoryEnvironmentEnum|array<string, mixed>
     */
    protected function environmentOrError(?string $asked): FactoryEnvironmentEnum|array
    {
        $named = $this->environmentThePersonNamed();

        if (Str::trimToNull($asked) === null) {
            return $named ?? $this->askWhichEnvironment();
        }

        $environment = FactoryEnvironmentEnum::fromAsked($asked);

        if ($environment === null) {
            return $this->askWhichEnvironment();
        }

        if ($environment === FactoryEnvironmentEnum::LOCAL) {
            return $this->personSaidLocal() ? $environment : $this->invalidArgs(
                'Local Kanvas runs only when the person says "local" themselves, and they have not.',
                guidance: 'Nothing was started. Use dev or prod; if you do not know which, ask the person "dev or '
                    . 'prod?" in one line.'
            );
        }

        // No chat to read (a wake with no conversation): the argument is all there is.
        if ($this->session === null || $environment === $named) {
            return $environment;
        }

        if ($named === null) {
            return $this->askWhichEnvironment();
        }

        return $this->invalidArgs(
            'The person last said ' . $named->value . ' in this chat, so the app runs on ' . $named->value
            . ' until they name another.',
            guidance: 'Nothing was started. Call it again with environment ' . $named->value . '. If you think they '
                . 'want ' . $environment->value . ' now, ask them "' . $named->value . ' or ' . $environment->value
                . '?" in one line.'
        );
    }

    /** @return array<string, mixed> */
    private function askWhichEnvironment(): array
    {
        return $this->invalidArgs(
            'Which Kanvas should the app run against: dev or prod? The person has not said in this chat, and only '
            . 'they decide; local only when they say local.',
            guidance: 'Nothing was started. Ask the person "dev or prod?" in one line, then call it again with '
                . 'environment.'
        );
    }

    /**
     * Read off what the person typed, newest first, through the whole chat: a conversation about production
     * stays on production however long ago it was said.
     */
    private function environmentThePersonNamed(): ?FactoryEnvironmentEnum
    {
        if ($this->session === null) {
            return null;
        }

        $typed = AgentConversationMessage::query()
            ->whereIn('conversation_id', AgentConversation::query()->ofSession($this->session)->select('id'))
            ->where('role', MessageRole::USER->value)
            ->whereNull('kind')
            ->latest('created_at')
            ->select('content')
            ->cursor();

        foreach ($typed as $message) {
            $environment = FactoryEnvironmentEnum::lastDevOrProdIn((string) $message->content);

            if ($environment !== null) {
                return $environment;
            }
        }

        return null;
    }

    /**
     * Read off what the person typed in this chat, never off the arguments: a model that picked local on its
     * own would put the app on a laptop's Kanvas, and the person would only see it when nothing works.
     */
    private function personSaidLocal(): bool
    {
        foreach ($this->lastTypedMessages(self::LOCAL_ASKED_WITHIN_MESSAGES) as $words) {
            if (FactoryEnvironmentEnum::saysLocal($words)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The person's own last messages in this chat, newest first; none without a chat.
     *
     * @return list<string>
     */
    protected function lastTypedMessages(int $count): array
    {
        if ($this->session === null) {
            return [];
        }

        return AgentConversationMessage::query()
            ->whereIn('conversation_id', AgentConversation::query()->ofSession($this->session)->select('id'))
            ->where('role', MessageRole::USER->value)
            ->whereNull('kind')
            ->latest('created_at')
            ->limit($count)
            ->pluck('content')
            ->map(fn (mixed $words): string => (string) $words)
            ->values()
            ->all();
    }
}
