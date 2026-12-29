<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Concerns;

use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessPermissionRequest;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessQuestion;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\SessionSecretRedactor;
use Kanvas\Intelligence\Agents\Enums\ArtifactComponentEnum;
use Kanvas\Intelligence\Agents\Services\ArtifactBlockService;
use Kanvas\NervousSystem\Plan\Actions\PostPlanActivityMessageAction;
use Kanvas\NervousSystem\Plan\Jobs\Traits\AnnouncesPlanOutcome;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\Social\Messages\Models\Message;
use Throwable;

/**
 * Everything a session says to humans goes to the plan's Activities channel — the room where the work
 * already lives, so a supervisor reads one feed rather than a second inbox.
 *
 * Every post is best-effort: a missing channel must never break polling, because the run itself is
 * still valid work whether or not anyone can read about it.
 */
trait PostsSessionActivity
{
    use AnnouncesPlanOutcome;

    /** @var array<int, SessionSecretRedactor> per session id, so a busy run reads its secrets once */
    private array $redactors = [];

    /**
     * Every word a run says to people passes through here: the agent may have read the repository's
     * secret files, and its notes, asks and replies are posted, notified and mirrored to Slack.
     */
    protected function redacted(AgentTaskSession $session, string $text): string
    {
        return ($this->redactors[$session->getId()] ??= SessionSecretRedactor::for($session))->redact($text);
    }

    /**
     * @param list<string> $narration
     */
    protected function postNarration(AgentTaskSession $session, array $narration): void
    {
        $text = trim(implode("\n\n", $narration));

        if ($text === '') {
            return;
        }

        $this->postToPlan($session, '🔧 ' . $text, 'coding_progress');

        // The person watching an attended job follows it through these notes, the way the opencode
        // console shows them: its own words, as they come.
        if ($session->isAttended()) {
            $this->postToChat($session, $text);
        }
    }

    protected function postQuestion(AgentTaskSession $session, HarnessQuestion $question): void
    {
        if ($this->somebodyIsInTheChat($session)) {
            $this->postToChat($session, '❓ ' . $question->describe() . "\n\nReply here with your answer.");

            return;
        }

        $this->postBlockingAsk(
            $session,
            "❓ The coding agent needs a decision:\n\n" . $question->describe()
                . $this->howToAnswer($session, 'question', $question->id),
            'coding_question',
            'Coding job waiting on an answer',
        );
    }

    /**
     * Everything waiting at once is one request: a run that asks for three things in a row is answered once.
     *
     * @param list<HarnessPermissionRequest> $permissions
     */
    protected function postPermissionRequests(AgentTaskSession $session, array $permissions): void
    {
        if ($this->somebodyIsInTheChat($session)) {
            foreach ($permissions as $permission) {
                $this->postToChat(
                    $session,
                    "🔐 It wants to run:\n\n`" . $permission->describe() . "`\n\n"
                    . 'Reply **yes** (this once), **always**, or **no**.'
                );
            }

            return;
        }

        $this->postBlockingAsk(
            $session,
            '🔐 **The coding agent needs your OK to run:**' . $this->permissionText($session, $permissions),
            'coding_permission',
            'Coding job waiting on a permission',
            $this->permissionCard($session, $permissions),
        );
    }

    /**
     * @param list<HarnessPermissionRequest> $permissions
     */
    protected function permissionText(AgentTaskSession $session, array $permissions): string
    {
        $commands = array_merge(...array_map(
            static fn (HarnessPermissionRequest $permission): array => $permission->lines(),
            $permissions
        ));

        return "\n\n```\n" . str_replace('```', '``', implode("\n", $commands)) . "\n```\n\n"
            . 'Reply **allow once**, **allow for this job** or **deny**.' . "\n"
            . 'Job ' . $session->task_id . ' · ' . $this->permissionIds($permissions);
    }

    /**
     * Each button names the exact requests it answers, so a later one is never covered by an earlier yes.
     *
     * @param list<HarnessPermissionRequest> $permissions
     */
    protected function permissionCard(AgentTaskSession $session, array $permissions): string
    {
        $which = ' job ' . $session->task_id . ', permission ' . $this->permissionIds($permissions) . '.';

        return new ArtifactBlockService()->render(ArtifactComponentEnum::ACTIONS, null, ['items' => [
            ['label' => 'Allow once', 'message' => 'Allow once:' . $which, 'variant' => 'default'],
            ['label' => 'Allow for this job', 'message' => 'Always allow for the rest of the job:' . $which],
            ['label' => 'Deny', 'message' => 'Deny:' . $which, 'variant' => 'destructive'],
        ]]);
    }

    /**
     * @param list<HarnessPermissionRequest> $permissions
     */
    private function permissionIds(array $permissions): string
    {
        return implode(', ', array_map(
            static fn (HarnessPermissionRequest $permission): string => $permission->id,
            $permissions
        ));
    }

    /** A task run is a chat nobody types into: an ask left there is never answered. */
    private function somebodyIsInTheChat(AgentTaskSession $session): bool
    {
        return $session->isAttended() || ($session->isChat() && ! $session->isTaskRun());
    }

    /**
     * A finished job, said everywhere `AnnouncesPlanOutcome` reaches. The board message comes back so
     * the caller can attach to it; the other two deliveries have nothing to attach to.
     */
    protected function announceCodingResult(Plan $plan, string $title, string $body): ?Message
    {
        $message = $this->postToPlanBoard(
            $plan,
            $body,
            'coding_job_result',
            'coding-job-alert',
        );
        $this->alsoPostToOriginConversation($plan, $body, 'coding_job_result');
        $this->notifyTheAsker($plan, $title, $body);

        return $message;
    }

    /**
     * The two ids a person needs to hand this back to the agent.
     *
     * Without them the alert says what is being asked and nothing about which job or which request, so
     * answering means going and looking both up — and the agent, which can clear this itself, is never
     * told to. Named `job` because that is what the agent's tools call it; the column is `task_id`.
     */
    private function howToAnswer(AgentTaskSession $session, string $kind, string $id): string
    {
        return "\n\nJob " . $session->task_id . ' · ' . $kind . ' `' . $id . '`'
            . "\nAsk the agent to answer it — it has the tool and does not need you to click anything.";
    }

    /**
     * Mentioned and notified like a finished job, and said where the work was asked as well as on the
     * board: the person who can answer reads their conversation, not the plan's Activities channel.
     * Still `from_ia`, so no agent is woken by it; `ChaseWaitingRunAction` wakes the one that should be.
     */
    protected function postBlockingAsk(
        AgentTaskSession $session,
        string $body,
        string $verb,
        string $title,
        string $card = ''
    ): void {
        /** @var Plan|null $plan */
        $plan = $session->plan;

        if ($plan === null) {
            return;
        }

        $body = $this->redacted($session, $body);

        $this->postToPlan($session, ($this->mentionFor($plan) ?? '') . $body, $verb);
        $this->notifyTheAsker($plan, $title, $body);

        try {
            $this->alsoPostToOriginConversation(
                plan: $plan,
                body: $body,
                verb: $verb,
                card: $card,
            );
        } catch (Throwable $e) {
            report($e);
        }

        $this->alsoAskWhereTheWorkWasRequested(
            $session,
            $body,
            $verb,
            $card
        );
    }

    /**
     * A delegated run (a factory step) works on a plan of its own that nobody reads, and its asker is
     * the orchestrator's bot user, which `notifyTheAsker` skips. The person who wanted the work is in the
     * conversation behind the step the run serves, so the ask goes there too, or the run waits unseen.
     */
    private function alsoAskWhereTheWorkWasRequested(
        AgentTaskSession $session,
        string $body,
        string $verb,
        string $card
    ): void {
        try {
            $requested = $session->task?->parent?->plan;

            if ($requested === null) {
                return;
            }

            $who = $session->agent?->name;

            $this->alsoPostToOriginConversation(
                plan: $requested,
                body: ($who !== null ? '**' . $who . '** · ' : '') . $body,
                verb: $verb,
                card: $card,
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Into the conversation a coding chat answers to, as the agent, through the plan's origin — the
     * same transcript + broadcast + connector path a finished job's report takes.
     */
    /**
     * Name and link per file, in the message text itself: a conversation relayed to a connector (Slack,
     * email) carries text only, and an attachment alone would never reach it.
     *
     * @param list<Filesystem> $files
     */
    protected function fileLines(string $heading, array $files): string
    {
        if ($files === []) {
            return '';
        }

        return "\n\n" . $heading . ":\n" . implode("\n", array_map(
            static fn (Filesystem $file): string => '· ' . $file->name . ' — ' . $file->url,
            $files
        ));
    }

    /**
     * As real attachments, so the files show in the thread and not only as links. One field per kind
     * (`output`, `screenshot`), whether the files arrive mid-job or at the end.
     *
     * @param list<Filesystem> $files
     */
    protected function attachFiles(?Message $message, array $files, string $fieldName): void
    {
        if ($message === null) {
            return;
        }

        foreach ($files as $file) {
            try {
                $message->addFile($file, $fieldName);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    protected function postToChat(AgentTaskSession $session, string $content): ?Message
    {
        try {
            /** @var Plan|null $plan */
            $plan = $session->plan;

            if ($plan === null) {
                return null;
            }

            $this->bindChatOrigin($session, $plan);

            return $this->alsoPostToOriginConversation(
                plan: $plan,
                body: $this->redacted($session, $content),
                verb: 'coding_chat',
                mention: false,
            );
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * A conversation's channel is created when the kernel persists its first turn — after the turn ran.
     * A chat opened by that first message therefore records its plan with no origin channel, and every
     * delivery would be dropped. By the time anything is posted the channel exists, so it is bound here.
     */
    private function bindChatOrigin(AgentTaskSession $session, Plan $plan): void
    {
        if ($plan->origin_channel_id !== null) {
            return;
        }

        $channelId = ($session->chatSession ?? $session->attendedSession)?->channel_id;

        if ($channelId === null) {
            return;
        }

        $plan->origin_channel_id = $channelId;
        $plan->saveQuietly();
        $plan->unsetRelation('originChannel');
    }

    protected function postToPlan(AgentTaskSession $session, string $content, string $verb): void
    {
        try {
            /** @var Plan|null $plan */
            $plan = $session->plan;

            if ($plan === null) {
                return;
            }

            new PostPlanActivityMessageAction(
                plan: $plan,
                content: $this->redacted($session, $content),
                verb: $verb,
                // Without this an @mention in the agent's own narration wakes the agent it names, and
                // two agents talk to each other until the budget is gone.
                extraPayload: ['from_ia' => true],
            )->execute();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
