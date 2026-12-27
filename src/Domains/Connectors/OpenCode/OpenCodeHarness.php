<?php

declare(strict_types=1);

namespace Kanvas\Connectors\OpenCode;

use Baka\Support\Str;
use Kanvas\Connectors\OpenCode\Services\CodingModelResolver;
use Kanvas\Connectors\OpenCode\Support\ShellRules;
use Kanvas\Intelligence\AgentRuntime\Harness\Contracts\CodingHarness;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessDiff;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessPermissionRequest;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessPrompt;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessQuestion;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessTick;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessUsage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\PermissionDecisionEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\HarnessTransportException;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Override;

class OpenCodeHarness implements CodingHarness
{
    private const int MESSAGE_PAGE_SIZE = 100;
    private const int MAX_MESSAGE_PAGES = 50;
    private const array LIMIT_ERRORS = ['provider.quota', 'provider.chatgpt-limit'];
    private const array SIGN_IN_ERRORS = ['provider.auth', 'provider.no-route'];
    private const int DEFAULT_LIMIT_MS = 3_600_000;

    public function __construct(
        private readonly Client $client,
    ) {
    }

    #[Override]
    public function name(): HarnessEnum
    {
        return HarnessEnum::OPENCODE;
    }

    #[Override]
    public function start(AgentTaskSession $session, HarnessPrompt $prompt): void
    {
        $model = $this->modelRef($session);
        $created = $this->client->createSession($model, $this->directory($session));
        $sessionId = (string) ($created['id'] ?? '');

        if ($sessionId === '') {
            throw new HarnessTransportException('opencode did not return a session id');
        }

        $session->startTurn($sessionId);

        // Belt and braces: the model is passed at creation AND set explicitly, because a session that
        // cannot resolve the configured provider silently falls back to the runtime's own hosted model
        // — which means sending tenant code somewhere nobody chose.
        if ($model !== null) {
            $this->client->setModel($sessionId, $model);
        }

        $this->client->prompt($sessionId, $prompt->toText());

        // A cancel that read the row before the turn had an id had nothing to interrupt.
        if ($session->endedElsewhere()) {
            $this->stop($session);
            $session->assertNotEndedElsewhere();
        }
    }

    #[Override]
    public function steer(AgentTaskSession $session, string $message): void
    {
        $this->client->prompt($this->sessionId($session), $message, 'steer');
    }

    #[Override]
    public function switchModel(AgentTaskSession $session): void
    {
        $model = $this->modelRef($session);

        if ($model !== null) {
            $this->client->setModel($this->sessionId($session), $model);
        }
    }

    #[Override]
    public function ask(AgentTaskSession $session, string $message): void
    {
        $this->client->prompt($this->sessionId($session), $message, 'queue');
    }

    #[Override]
    public function poll(AgentTaskSession $session): HarnessTick
    {
        $sessionId = $this->sessionId($session);

        // Deliberately read from the start, not from the stored cursor: usage and status are computed
        // over the WHOLE conversation, and a page starting mid-way would report a fraction of the
        // tokens as the total. The cursor is carried so the runtime can tell us where the page ended,
        // and `narrationSince` is what avoids repeating lines already posted.
        $page = $this->allMessages($sessionId);
        $permissions = $this->client->pendingPermissions($sessionId);
        $forms = $this->client->pendingForms($sessionId);

        $assistant = $this->ofType($page['messages'], 'assistant');
        $idle = $this->ofType($page['messages'], 'idle');
        $turnOffset = (int) $session->turn_offset;
        $currentTurnIdle = array_slice($idle, $turnOffset);
        $questions = $this->mapForms($forms);
        $currentTurn = $this->currentTurn($assistant, $idle, $turnOffset);
        $settledIdle = $this->settledIdle($page['messages'], $currentTurnIdle);
        $error = $this->withSignInHelp($session, $this->lastError($settledIdle, $currentTurn));
        [$refused, $runnable] = $this->refusedCommands($session, $currentTurn);

        return new HarnessTick(
            status: $this->resolveStatus(
                $assistant,
                $settledIdle,
                $permissions,
                $questions,
                $error
            ),
            usage: $this->sumUsage($assistant),
            narration: $this->narrationSince($assistant, $session->last_message_at),
            permissions: $this->mapPermissions($permissions),
            questions: $questions,
            // A subscription job may have changed model on purpose: its earlier turns are the old one's.
            modelsObserved: $this->modelsObserved($session->usesSubscription() ? $currentTurn : $assistant),
            cursor: $page['cursor'],
            lastMessageAt: $this->newestMessageAt($assistant),
            error: $error,
            closedTurns: count($idle),
            lastSaid: $this->lastSaid($assistant),
            turnReply: $this->lastSaid($currentTurn),
            activity: $this->latestStep($currentTurn, $this->directory($session)),
            turnStartedAt: $this->turnStartedAt($currentTurn),
            refusedCommands: $refused,
            runnableCommands: $runnable,
            billedUsage: $session->usesSubscription() ? $this->sumUsage($this->billed($assistant)) : null,
            limitedUntil: $this->limitedUntil($settledIdle),
        );
    }

    /**
     * @param list<array<string, mixed>> $currentTurn
     */
    private function latestStep(array $currentTurn, ?string $directory): ?string
    {
        foreach (array_reverse($currentTurn) as $message) {
            $content = is_array($message['content'] ?? null) ? $message['content'] : [];

            foreach (array_reverse($content) as $part) {
                if (is_array($part) && ($part['type'] ?? '') === 'tool') {
                    return $this->describeStep($part, $directory);
                }
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $currentTurn
     * @return array{0: list<string>, 1: list<string>} refused, and allowed but sharing a line with it
     */
    private function refusedCommands(AgentTaskSession $session, array $currentTurn): array
    {
        $rules = null;
        $refused = [];
        $runnable = [];
        $ran = [];

        foreach ($currentTurn as $message) {
            foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $part) {
                $command = $part['state']['input']['command'] ?? null;

                if (! is_string($command)) {
                    continue;
                }

                if (($part['state']['error']['type'] ?? null) !== 'permission.rejected') {
                    $ran[] = trim($command);

                    continue;
                }

                $rules ??= ShellRules::givenTo($session);
                $line = $rules->takeApart($command);
                $refused = [...$refused, ...$line['refused']];
                $runnable = [...$runnable, ...$line['allowed']];
            }
        }

        return [array_values(array_unique($refused)), array_values(array_unique(array_diff($runnable, $ran)))];
    }

    /**
     * A 2.2 tool part is `{name, state: {input}}`. The patch tool names its file only inside the patch text.
     *
     * @param array<string, mixed> $part
     */
    private function describeStep(array $part, ?string $directory): string
    {
        $tool = is_string($part['name'] ?? null) ? $part['name'] : 'a tool';
        $input = is_array($part['state']['input'] ?? null) ? $part['state']['input'] : [];
        $patched = is_string($input['patchText'] ?? null)
            && preg_match('/^\*\*\* (?:Add|Update|Delete) File: (.+)$/m', $input['patchText'], $match) === 1
            ? trim($match[1])
            : null;
        $path = $input['filePath'] ?? $input['path'] ?? $patched;
        $path = is_string($path) ? ($directory !== null ? Str::after($path, rtrim($directory, '/') . '/') : $path) : null;
        $command = is_string($input['command'] ?? null) ? trim(strtok($input['command'], "\n") ?: '') : '';

        return match (true) {
            in_array($tool, ['shell', 'bash'], true) && $command !== '' => 'running `' . Str::limit($command, 80) . '`',
            $tool === 'read' && $path !== null => 'reading `' . $path . '`',
            in_array($tool, ['edit', 'write', 'patch', 'multiedit', 'apply_patch'], true) => 'editing ' . ($path !== null ? '`' . $path . '`' : 'files'),
            in_array($tool, ['grep', 'glob', 'list', 'codesearch'], true) => 'searching the code',
            default => 'using ' . $tool,
        };
    }

    /**
     * opencode writes `time.created` in milliseconds.
     *
     * @param list<array<string, mixed>> $currentTurn
     */
    private function turnStartedAt(array $currentTurn): ?int
    {
        $times = self::createdTimes($currentTurn);

        return $times === [] ? null : intdiv(min($times), 1000);
    }

    /**
     * @param array<string, mixed> $message
     */
    private static function createdAt(array $message): int
    {
        return (int) ($message['time']['created'] ?? 0);
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @return list<int>
     */
    private static function createdTimes(array $messages): array
    {
        return array_values(array_filter(
            array_map(self::createdAt(...), $messages),
            static fn (int $at): bool => $at > 0
        ));
    }

    /**
     * Every page, not the first. The endpoint caps a page at 100 messages and a long run passes that
     * well before it finishes; one page loses the turn's closing `idle` and every token after message
     * 100, so the session could only ever end at the time limit.
     *
     * @return array{messages: list<array<string, mixed>>, cursor: string|null}
     */
    private function allMessages(string $sessionId): array
    {
        $messages = [];
        $cursor = null;
        $restarted = false;

        for ($pages = 0; $pages < self::MAX_MESSAGE_PAGES; $pages++) {
            try {
                $page = $this->client->messages($sessionId, $cursor, self::MESSAGE_PAGE_SIZE);
            } catch (HarnessTransportException $e) {
                // A cursor only goes stale between two pages of one read, when the runtime compacted
                // or restarted in the gap. The history is still there; it just has to be read from the
                // top again. Once — a second InvalidCursorError is a real fault.
                if ($restarted || ! self::isApiError($e, 'InvalidCursor')) {
                    throw $e;
                }

                $restarted = true;
                $messages = [];
                $cursor = null;

                continue;
            }

            $messages = [...$messages, ...$page['messages']];

            if (count($page['messages']) < self::MESSAGE_PAGE_SIZE || $page['cursor'] === $cursor) {
                return ['messages' => $messages, 'cursor' => $page['cursor']];
            }

            $cursor = $page['cursor'];
        }

        return ['messages' => $messages, 'cursor' => $cursor];
    }

    /**
     * @param list<array<string, mixed>> $assistant
     */
    private function lastSaid(array $assistant): ?string
    {
        foreach (array_reverse($assistant) as $message) {
            $text = $this->textOf($message);

            if ($text !== '') {
                return $text;
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @return list<array<string, mixed>>
     */
    private function ofType(array $messages, string $type): array
    {
        return array_values(array_filter(
            $messages,
            static fn (array $message): bool => ($message['type'] ?? '') === $type
        ));
    }

    #[Override]
    public function answerPermission(
        AgentTaskSession $session,
        string $permissionId,
        PermissionDecisionEnum $decision
    ): void {
        try {
            $this->client->replyPermission($this->sessionId($session), $permissionId, $decision->value);
        } catch (HarnessTransportException $e) {
            // Answering twice is PermissionNotFoundError. Someone else decided first, which is a race
            // we tolerate rather than an error worth surfacing.
            if (! self::isApiError($e, 'PermissionNotFound')) {
                throw $e;
            }
        }
    }

    /**
     * `$questionId` is a v2 form id. A single-field form takes the answer directly; a multi-field one
     * cannot be answered from one string, and guessing which field it belongs to would submit the wrong
     * value silently, so it refuses and names the fields instead.
     */
    #[Override]
    public function answerQuestion(AgentTaskSession $session, string $questionId, string $answer): void
    {
        $sessionId = $this->sessionId($session);
        $fields = [];

        foreach ($this->client->pendingForms($sessionId) as $form) {
            if (($form['id'] ?? null) === $questionId && is_array($form['fields'] ?? null)) {
                $fields = $form['fields'];

                break;
            }
        }

        $keys = array_values(array_filter(array_map(
            static fn (mixed $field): ?string => is_array($field) && is_string($field['key'] ?? null)
                ? $field['key']
                : null,
            $fields
        )));

        if (count($keys) !== 1) {
            throw new HarnessTransportException(
                'Form ' . $questionId . ' expects ' . count($keys) . ' fields ('
                . implode(', ', $keys) . '), so it cannot be answered with a single value.'
            );
        }

        try {
            $this->client->replyForm($sessionId, $questionId, [$keys[0] => $answer]);
        } catch (HarnessTransportException $e) {
            // The form's twin of PermissionNotFound: somebody answered first, the session has moved on.
            if (! self::isApiError($e, 'FormAlreadySettled')) {
                throw $e;
            }
        }
    }

    #[Override]
    public function stop(AgentTaskSession $session): void
    {
        if ($session->external_session_id === null) {
            return;
        }

        $this->client->interrupt($session->external_session_id);
    }

    #[Override]
    public function diff(AgentTaskSession $session): HarnessDiff
    {
        $files = [];

        foreach ($this->client->vcsChanges($this->directory($session)) as $entry) {
            $file = $entry['file'] ?? null;

            if (! is_string($file)) {
                continue;
            }

            $files[] = [
                'file' => $file,
                'additions' => (int) ($entry['additions'] ?? 0),
                'deletions' => (int) ($entry['deletions'] ?? 0),
                'status' => (string) ($entry['status'] ?? 'modified'),
            ];
        }

        return new HarnessDiff($files);
    }

    #[Override]
    public function patch(AgentTaskSession $session): string
    {
        return $this->client->rawDiff($this->directory($session));
    }

    #[Override]
    public function readFile(AgentTaskSession $session, string $path): string
    {
        return $this->client->readFile($path);
    }

    /**
     * @return array<string, string>|null
     */
    private function modelRef(AgentTaskSession $session): ?array
    {
        if ($session->provider === null || $session->model === null) {
            return null;
        }

        return ['providerID' => $session->provider, 'id' => $session->model];
    }

    /**
     * The directory this session works in, as the CONTAINER sees it.
     *
     * Everything task-scoped hangs off this: which project config resolves, and therefore which
     * provider and permissions apply, and which working tree a diff describes. Without it the runtime
     * falls back to its own working directory and every task on the container shares one tree.
     */
    private function directory(AgentTaskSession $session): ?string
    {
        $directory = $session->session_data_path;

        return $directory === null || $directory === '' ? null : $directory;
    }

    private function sessionId(AgentTaskSession $session): string
    {
        $sessionId = $session->external_session_id;

        if ($sessionId === null || $sessionId === '') {
            throw new HarnessTransportException('Session ' . $session->uuid . ' has no opencode session id');
        }

        return $sessionId;
    }

    /**
     * The current turn's idles, or none while a prompt or step is newer than the last of them: a message
     * that reaches the runtime after a turn's `idle` starts another turn, and that idle must not end it,
     * or the chat delivers the old reply and stops polling the turn still running.
     *
     * @param list<array<string, mixed>> $messages
     * @param list<array<string, mixed>> $currentTurnIdle
     * @return list<array<string, mixed>>
     */
    private function settledIdle(array $messages, array $currentTurnIdle): array
    {
        $lastIdleAt = max([0, ...self::createdTimes($currentTurnIdle)]);
        $workAfterIt = array_filter(
            $messages,
            static fn (array $message): bool => in_array($message['type'] ?? '', ['user', 'assistant'], true)
                && self::createdAt($message) > $lastIdleAt
        );

        return $workAfterIt === [] ? $currentTurnIdle : [];
    }

    /**
     * @param list<array<string, mixed>> $assistant
     * @param list<array<string, mixed>> $idle
     * @param list<array<string, mixed>> $permissions
     * @param list<HarnessQuestion>      $questions   already mapped: an unreadable question must not
     *                                                park the session with nothing to answer
     */
    private function resolveStatus(
        array $assistant,
        array $idle,
        array $permissions,
        array $questions,
        ?string $error
    ): HarnessStatusEnum {
        if ($permissions !== []) {
            return HarnessStatusEnum::AWAITING_PERMISSION;
        }

        if ($questions !== []) {
            return HarnessStatusEnum::AWAITING_ANSWER;
        }

        if ($error !== null) {
            return HarnessStatusEnum::FAILED;
        }

        // v2 closes a turn with an explicit `idle` message, which is a far better signal than inferring
        // the end from every assistant message having completed — a turn that is between steps has
        // completed messages and is not finished.
        if ($idle !== []) {
            return HarnessStatusEnum::IDLE;
        }

        if ($assistant === []) {
            return HarnessStatusEnum::STARTING;
        }

        return HarnessStatusEnum::RUNNING;
    }

    /**
     * @param list<array<string, mixed>> $assistant
     */
    private function sumUsage(array $assistant): HarnessUsage
    {
        $usage = new HarnessUsage();

        foreach ($assistant as $message) {
            $tokens = $message['tokens'] ?? null;

            if (! is_array($tokens)) {
                continue;
            }

            $usage = $usage->plus(new HarnessUsage(
                inputTokens: (int) ($tokens['input'] ?? 0),
                outputTokens: (int) ($tokens['output'] ?? 0),
                cacheReadTokens: (int) ($tokens['cache']['read'] ?? 0),
                cacheWriteTokens: (int) ($tokens['cache']['write'] ?? 0),
                reasoningTokens: (int) ($tokens['reasoning'] ?? 0),
            ));
        }

        return $usage;
    }

    /**
     * @param list<array<string, mixed>> $assistant
     * @return list<string>
     */
    private function narrationSince(array $assistant, ?int $lastMessageAt): array
    {
        $ordered = $assistant;
        usort(
            $ordered,
            static fn (array $a, array $b): int => self::createdAt($a) <=> self::createdAt($b)
        );

        $narration = [];

        foreach ($ordered as $message) {
            $createdAt = self::createdAt($message);

            if ($lastMessageAt !== null && $createdAt <= $lastMessageAt) {
                continue;
            }

            $text = $this->textOf($message);

            if ($text !== '') {
                $narration[] = $text;
            }
        }

        return $narration;
    }

    /**
     * @param array<string, mixed> $message
     */
    private function textOf(array $message): string
    {
        $content = $message['content'] ?? [];

        if (! is_array($content)) {
            return '';
        }

        $parts = [];

        foreach ($content as $part) {
            if (is_array($part) && ($part['type'] ?? '') === 'text' && is_string($part['text'] ?? null)) {
                $parts[] = $part['text'];
            }
        }

        return trim(implode("\n", $parts));
    }

    /**
     * @param list<array<string, mixed>> $assistant
     */
    private function newestMessageAt(array $assistant): ?int
    {
        $times = self::createdTimes($assistant);

        return $times === [] ? null : max($times);
    }

    /**
     * @param list<array<string, mixed>> $assistant
     * @return list<string>
     */
    private function modelsObserved(array $assistant): array
    {
        $models = [];

        foreach ($assistant as $message) {
            $model = $message['model']['id'] ?? null;

            if (is_string($model) && ! in_array($model, $models, true)) {
                $models[] = $model;
            }
        }

        return $models;
    }

    /**
     * @param list<array<string, mixed>> $permissions
     * @return list<HarnessPermissionRequest>
     */
    private function mapPermissions(array $permissions): array
    {
        $mapped = [];

        foreach ($permissions as $permission) {
            $id = $permission['id'] ?? null;

            if (! is_string($id)) {
                continue;
            }

            $resources = $permission['resources'] ?? [];

            $mapped[] = new HarnessPermissionRequest(
                id: $id,
                action: (string) ($permission['action'] ?? 'unknown'),
                resources: is_array($resources) ? array_values(array_filter($resources, 'is_string')) : [],
                callId: $this->permissionCallId($permission),
            );
        }

        return $mapped;
    }

    /**
     * The transport folds the API's `{_tag: "XError"}` body into the exception message, so the tag is
     * the only stable thing to match on — status codes differ between the errors that mean "already
     * decided" (404, 409) and the ones that mean "stop" (400).
     */
    private static function isApiError(HarnessTransportException $e, string $tag): bool
    {
        return str_contains($e->getMessage(), $tag);
    }

    /**
     * `source.id` from 2.2.0; `source.callID` on 2.0.16.
     *
     * @param array<string, mixed> $permission
     */
    private function permissionCallId(array $permission): ?string
    {
        $source = $permission['source'] ?? null;

        if (! is_array($source)) {
            return null;
        }

        foreach (['id', 'callID'] as $key) {
            if (is_string($source[$key] ?? null) && $source[$key] !== '') {
                return $source[$key];
            }
        }

        return null;
    }

    /**
     * A form is v2's "the agent is blocked on a human". Only the title and field titles are surfaced —
     * enough for a person to see what is being asked and answer it.
     *
     * @param list<array<string, mixed>> $forms
     * @return list<HarnessQuestion>
     */
    private function mapForms(array $forms): array
    {
        $mapped = [];

        foreach ($forms as $form) {
            $title = $form['title'] ?? null;
            $id = $form['id'] ?? null;

            // No id means nothing can answer it, so parking the session on it would strand the job.
            if (! is_string($title) || $title === '' || ! is_string($id) || $id === '') {
                continue;
            }

            $fields = array_values(array_filter(
                array_map(
                    static fn (mixed $field): ?string => is_array($field) && is_string($field['title'] ?? null)
                        ? $field['title']
                        : null,
                    is_array($form['fields'] ?? null) ? $form['fields'] : []
                )
            ));

            $mapped[] = new HarnessQuestion(id: $id, title: $title, fields: $fields);
        }

        return $mapped;
    }

    /**
     * v2 ends every turn with an `idle` message carrying its outcome, so a failure is a fact on the
     * conversation rather than something inferred.
     *
     * The idle message carries the error from 2.2.0 on; 2.0.16 left a bare `{outcome: "failed"}` idle and
     * put the structured error — type, message, HTTP status — on the assistant message it ended
     * (`finish: "error"`). Both are read, idle first, so an out-of-credits run never reads the same as
     * any other failure on either version.
     *
     * `interrupted` is the outcome of a turn Kanvas itself cut short (the time or cost limit, a cancel):
     * every caller that interrupts either stops polling or moves `turn_offset` past this idle, so it is
     * reported like any other non-success here rather than special-cased on a guess about who did it.
     *
     * It is still not the whole story: a provider that cannot be resolved never reaches the API at all
     * and appears only in the container log. Absence of an error here is not evidence of health — the
     * poller's wall clock is what catches the rest.
     *
     * Only the newest idle decides: a turn the person stopped, followed by one that succeeded, succeeded.
     *
     * @param list<array<string, mixed>> $idle      the current turn's idle messages
     * @param list<array<string, mixed>> $assistant the current turn's assistant messages
     */
    private function lastError(array $idle, array $assistant): ?string
    {
        $newest = $idle === [] ? [] : $idle[array_key_last($idle)];
        $outcome = $newest['outcome'] ?? null;

        if (! is_string($outcome) || $outcome === 'succeeded') {
            return null;
        }

        return $this->describeError($newest['error'] ?? null)
            ?? $this->lastAssistantError($assistant)
            ?? 'the run ended as "' . $outcome . '"';
    }

    /**
     * When the model that ended the turn can be used again, or null when it ended for any other reason. The
     * plan says so itself (`resets_at`); without it, an hour from the failure is worth another try.
     *
     * @param list<array<string, mixed>> $idle
     */
    private function limitedUntil(array $idle): ?int
    {
        $newest = $idle === [] ? [] : $idle[array_key_last($idle)];
        $error = is_array($newest['error'] ?? null) ? $newest['error'] : [];

        if (! in_array($error['type'] ?? null, self::LIMIT_ERRORS, true)) {
            return null;
        }

        $body = json_decode((string) ($error['response']['body'] ?? ''), true);
        $resetsAt = is_array($body) ? data_get($body, 'error.resets_at') : null;

        return is_int($resetsAt)
            ? $resetsAt
            : intdiv(self::createdAt($newest) + (int) ($error['retryAfterMs'] ?? self::DEFAULT_LIMIT_MS), 1000);
    }

    /**
     * @param list<array<string, mixed>> $assistant
     * @return list<array<string, mixed>>
     */
    private function billed(array $assistant): array
    {
        return array_values(array_filter(
            $assistant,
            static fn (array $message): bool =>
                ($message['model']['providerID'] ?? null) !== CodingModelResolver::SUBSCRIPTION_PROVIDER
        ));
    }

    /**
     * opencode reports a missing login as "Model unavailable", and only a person at the machine can sign in.
     */
    private function withSignInHelp(AgentTaskSession $session, ?string $error): ?string
    {
        if ($error === null
            || $session->provider !== CodingModelResolver::SUBSCRIPTION_PROVIDER
            || ! $session->usesSubscription()
            || ! Str::startsWith($error, self::SIGN_IN_ERRORS)
        ) {
            return $error;
        }

        return 'The ChatGPT login of this agent does not work or does not include ' . $session->model
            . '. A person has to run this on ' . ($session->machine?->name ?? 'its machine')
            . ': kanvas-agent coding login --agent ' . $session->agent_id . ' (' . $error . ')';
    }

    /**
     * @param list<array<string, mixed>> $assistant
     */
    private function lastAssistantError(array $assistant): ?string
    {
        foreach (array_reverse($assistant) as $message) {
            $described = $this->describeError($message['error'] ?? null);

            if ($described !== null) {
                return $described;
            }
        }

        return null;
    }

    /**
     * `Session.StructuredError`: `{type, message, status?, response?: {body}}`. The type and status are
     * what tell a reader "out of credits" apart from "bad key" without opening the container log.
     */
    private function describeError(mixed $error): ?string
    {
        if (! is_array($error) || ! is_string($error['message'] ?? null) || $error['message'] === '') {
            return null;
        }

        $prefix = implode(' ', array_filter([
            is_string($error['type'] ?? null) ? $error['type'] : null,
            is_int($error['status'] ?? null) ? '(HTTP ' . $error['status'] . ')' : null,
        ]));

        return $prefix === '' ? $error['message'] : $prefix . ': ' . $error['message'];
    }

    /**
     * The messages after the idle that closed the previous turn. A resumed session's history still
     * holds the turn its pause aborted, and that turn's errors are not this turn's.
     *
     * @param list<array<string, mixed>> $messages
     * @param list<array<string, mixed>> $idle     every idle message, not just the current turn's
     * @return list<array<string, mixed>>
     */
    private function currentTurn(array $messages, array $idle, int $turnOffset): array
    {
        $turnStartedAt = self::createdAt($idle[$turnOffset - 1] ?? []);

        return array_values(array_filter(
            $messages,
            static fn (array $message): bool => self::createdAt($message) > $turnStartedAt
        ));
    }
}
