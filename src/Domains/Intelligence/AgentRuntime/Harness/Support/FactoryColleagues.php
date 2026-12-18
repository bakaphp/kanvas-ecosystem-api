<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Support;

use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessQuestion;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryProjectSettingEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Plan\Actions\PostPlanActivityMessageAction;
use Kanvas\NervousSystem\Project\Models\Project;
use Throwable;

/**
 * The other coding agents on an app, whom a task run may ask what only they know (the builder asking the
 * designer how a screen behaves). Addressed by starting the question with `@Name`; anything else asked is
 * still the person's.
 *
 * The question in flight is kept on the run answering it, as a custom field: the poller reads it there to
 * tell the answer turn from the run's own work.
 */
final class FactoryColleagues
{
    public const string PENDING = 'colleague_question';
    public const string TURNS_SPENT = 'colleague_turns';

    /**
     * @return list<array{agent: Agent, role: string}>
     */
    public static function of(Project $project, Agent $agent): array
    {
        $colleagues = [];
        $roles = [
            'builds' => FactoryProjectSettingEnum::builderFor($project),
            'designs' => FactoryProjectSettingEnum::designerFor($project),
        ];

        foreach ($roles as $role => $colleague) {
            if ($colleague !== null && $colleague->getId() !== $agent->getId()) {
                $colleagues[$colleague->getId()] ??= ['agent' => $colleague, 'role' => $role];
            }
        }

        return array_values($colleagues);
    }

    /** A form with several fields cannot take one teammate's reply, so it stays the person's. */
    public static function addressedIn(AgentTaskSession $run, HarnessQuestion $question): ?Agent
    {
        $project = $run->project();
        $agent = $run->agent;

        if (! $run->isTaskRun() || $project === null || $agent === null || count($question->fields) > 1) {
            return null;
        }

        foreach (self::of($project, $agent) as ['agent' => $colleague]) {
            if (preg_match('/^\s*@' . preg_quote($colleague->name, '/') . '\b/iu', $question->title) === 1) {
                return $colleague;
            }
        }

        return null;
    }

    public static function howToAsk(Project $project, Agent $agent): ?string
    {
        $named = array_map(
            static fn (array $colleague): string => '@' . $colleague['agent']->name
                . ' (' . $colleague['role'] . ' this app)',
            self::of($project, $agent)
        );

        if ($named === []) {
            return null;
        }

        return 'The one exception is your teammates on this app: ' . implode(', ', $named) . '. If you need '
            . 'something only one of them can tell you, ask it with your question tool and start the question with '
            . 'their @name. Your run waits while they answer.';
    }

    /**
     * @return array{asker: int, question_id: string, question: string, fields?: list<string>, turns_before: int}|null
     */
    public static function pendingOn(AgentTaskSession $run): ?array
    {
        $pending = $run->get(self::PENDING);

        return is_array($pending) && isset($pending['asker'], $pending['question_id']) ? $pending : null;
    }

    /**
     * A question no teammate could take, put to the person in its place, with the asker's form fields.
     *
     * @param list<string> $fields
     */
    public static function forThePerson(
        string $questionId,
        string $question,
        array $fields,
        string $why
    ): HarnessQuestion {
        return new HarnessQuestion(
            id: $questionId,
            title: $question . "\n\n(" . $why . ', so this one is yours to answer.)',
            fields: $fields,
        );
    }

    /** Turns a run spent answering teammates, which its own budget of turns does not count. */
    public static function turnsSpent(AgentTaskSession $run): int
    {
        return (int) $run->get(self::TURNS_SPENT, 0);
    }

    /**
     * Said on the ticket, where whoever follows it reads the work. `from_ia`, so a name in it wakes nobody.
     */
    public static function tellTheTicket(AgentTaskSession $asker, string $line): void
    {
        try {
            $plan = $asker->task?->parent?->plan ?? $asker->plan;

            if ($plan === null) {
                return;
            }

            new PostPlanActivityMessageAction(
                plan: $plan,
                content: $line,
                author: $asker->agent?->user,
                verb: 'coding_colleague',
                extraPayload: ['from_ia' => true],
            )->execute();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
