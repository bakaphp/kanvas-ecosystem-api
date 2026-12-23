<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Concerns;

use Baka\Support\Str;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\StartFactoryStageAction;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\FactoryStage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryBillingEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryEnvironmentEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryProjectSettingEnum;
use Kanvas\Intelligence\Agents\Models\AgentConversation;
use Kanvas\Intelligence\Agents\Models\AgentConversationMessage;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\NervousSystem\Plan\Models\Plan;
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

    /** A wake about a plan started from another wake: the person's chat is a few origins up at most. */
    private const int ORIGINS_FOLLOWED = 5;

    /** "Kanvas IAP or RevenueCat?" → their answer, maybe with a word or two after it. */
    private const int BILLING_NAMED_WITHIN_MESSAGES = 3;

    /**
     * `$repository` may be left out once the project knows its app's repository: the first stage that names
     * one records it, so the orchestrator never has to retype the folder name right. `$askedAgain` is what
     * the person typed for a stage they may ask for again: an open one that is blocked goes back to the builder.
     * `$whenStarted` records what the stage settled, once it is on the board.
     * `$environment` is null for a stage that never runs the app (a pull request).
     *
     * @param Closure(Project, string): FactoryStage $build
     * @param Closure(Project, Plan, bool): void|null $whenStarted given the plan and whether it was already there
     *
     * @return array<string, mixed>
     */
    protected function startStage(
        int $projectId,
        ?string $repository,
        Closure $build,
        ?FactoryEnvironmentEnum $environment = null,
        ?string $askedAgain = null,
        ?Closure $whenStarted = null
    ): array {
        $project = $this->resolveProjectOrError($projectId);

        if (is_array($project)) {
            return $this->notFound($project);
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
            $action = new StartFactoryStageAction(
                $build($project, $repository),
                $orchestrator,
                $this->session,
                $askedAgain
            );
            $plan = $action->execute();
        } catch (ValidationException $e) {
            return $this->invalidArgs($e->getMessage(), guidance: 'Nothing was started. Fix that and call it again.');
        }

        FactoryProjectSettingEnum::rememberRepository($project, $repository);

        if ($whenStarted !== null) {
            $whenStarted($project, $plan, $action->reused());
        }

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

        $payload = array_filter([
            'plan_id' => $plan->getId(),
            'title' => $plan->title,
            'reused' => $action->reused(),
            'sent_back' => $action->sentBack() ?: null,
            'steps' => $steps,
        ], fn (mixed $value): bool => $value !== null);

        return $this->ok(
            $payload + array_filter(['environment' => $environment?->value]),
            match (true) {
                $action->sentBack() => 'This stage was blocked on the board as plan ' . $plan->getId() . ' and went '
                    . 'back to the builder, with the person\'s words added; nothing new was opened. Tell them in one '
                    . 'line that it is running again. You are woken when it finishes.',
                $action->reused() => 'This stage is already on the board as plan ' . $plan->getId() . '. Nothing new '
                    . 'was started: tell the person where it stands.',
                default => 'Started. The steps run on the factory machine in this order, already assigned: create, '
                    . 'assign or edit nothing more for them. You are woken when the last step finishes. A kickoff or '
                    . 'a ticket lands on the integration branch: start the next ticket of the approved plan without '
                    . 'asking, or start_factory_release after the last one. A fix lands there too and starts no '
                    . 'ticket: tell the person what changed. A release ends with a pull request into develop: give '
                    . 'the person its link, the one thing they review and merge. A pull request step '
                    . 'ends with its link too.',
            }
        );
    }

    /**
     * Which Kanvas the app talks to on the Mac: the dev or prod the person last named in this chat, until
     * they name another. Nobody named one, and the person is asked: the model never picks it.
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
            return $named ?? $this->askWhichEnvironment();
        }

        if ($environment === FactoryEnvironmentEnum::LOCAL) {
            return $this->personSaidLocal() ? $environment : $this->invalidArgs(
                'Local Kanvas runs only when the person says "local" themselves, and they have not.',
                guidance: 'Nothing was started. Use dev or prod; if you do not know which, ask the person "dev or '
                    . 'prod?" in one line.'
            );
        }

        // No person's chat to read (a wake on the project's own board): the argument is all there is.
        if ($this->personsChat() === null || $environment === $named) {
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
        $typed = $this->typedMessages()?->select('content')->cursor();

        return $typed === null ? null : $this->firstNamed(
            $typed->map(fn (AgentConversationMessage $row): string => (string) $row->content),
            FactoryEnvironmentEnum::lastDevOrProdIn(...)
        );
    }

    /**
     * Read off what the person typed in this chat, never off the arguments: a model that picked local on its
     * own would put the app on a laptop's Kanvas, and the person would only see it when nothing works.
     */
    private function personSaidLocal(): bool
    {
        return (bool) $this->typedMessages()
            ?->limit(self::LOCAL_ASKED_WITHIN_MESSAGES)
            ->pluck('content')
            ->contains(fn (mixed $said): bool => FactoryEnvironmentEnum::saysLocal((string) $said));
    }

    /**
     * How the app sells, as the person named it in their last few messages in this chat, never off the arguments:
     * the choice is for good, so a model that picked one on its own would decide the app's billing forever.
     */
    protected function billingThePersonNamed(): ?FactoryBillingEnum
    {
        return $this->firstNamed(
            $this->typedMessages()?->limit(self::BILLING_NAMED_WITHIN_MESSAGES)->pluck('content') ?? [],
            FactoryBillingEnum::namedIn(...)
        );
    }

    /**
     * What the person typed since the last reply that was not `$questions`, newest first: their request and
     * their answers to those questions, never words from an earlier exchange. None without a person's chat.
     *
     * @param list<string> $questions what the reply asked, matched case-insensitively
     *
     * @return list<string>
     */
    protected function answersSinceAsked(array $questions, int $atMost): array
    {
        $rows = $this->conversationRows()
            ?->whereIn('role', [MessageRole::USER->value, MessageRole::ASSISTANT->value])
            ->limit($atMost * 3)
            ->get(['role', 'content']) ?? [];
        $said = [];

        foreach ($rows as $row) {
            $text = (string) $row->content;

            if ($row->role === MessageRole::ASSISTANT->value) {
                $asked = array_filter($questions, fn (string $question): bool => stripos($text, $question) !== false);

                if ($asked === []) {
                    break;
                }

                continue;
            }

            $said[] = $text;

            if (count($said) >= $atMost) {
                break;
            }
        }

        return $said;
    }

    /**
     * @template T
     *
     * @param iterable<mixed> $messages newest first
     * @param callable(string): (T|null) $read
     *
     * @return T|null
     */
    protected function firstNamed(iterable $messages, callable $read): mixed
    {
        foreach ($messages as $words) {
            $named = $read((string) $words);

            if ($named !== null) {
                return $named;
            }
        }

        return null;
    }

    private function typedMessages(): ?Builder
    {
        return $this->conversationRows()?->where('role', MessageRole::USER->value);
    }

    private function conversationRows(): ?Builder
    {
        $chat = $this->personsChat();

        return $chat === null ? null : AgentConversationMessage::query()
            ->whereIn('conversation_id', AgentConversation::query()->ofSession($chat)->select('id'))
            ->whereNull('kind')
            ->latest('created_at')
            ->latest('id');
    }

    /**
     * The conversation a person typed in. A wake runs on a board session (a plan's or the project's), whose
     * user turns are Kanvas's own prompts: a plan's board reads the conversation that plan was asked in, and
     * the project's board has none.
     */
    protected function personsChat(): ?Session
    {
        $session = $this->session;

        for ($hop = 0; $session !== null && $hop < self::ORIGINS_FOLLOWED; $hop++) {
            if ($session->entity_namespace === Project::class) {
                return null;
            }

            if ($session->entity_namespace !== Plan::class) {
                return $session;
            }

            $session = Plan::query()
                ->fromApp($session->apps_id)
                ->fromCompany($session->companies_id)
                ->whereKey($session->entity_id)
                ->first()
                ?->originSession;
        }

        return null;
    }
}
