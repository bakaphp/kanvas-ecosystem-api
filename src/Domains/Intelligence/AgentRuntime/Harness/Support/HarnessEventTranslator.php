<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Support;

use Baka\Support\Str;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessActivity;

/**
 * opencode's `/api/event` stream (server-sent events, verified on 2.1.4), cut down to what a person
 * follows: the agent's finished notes, the tools it calls and the end of the run.
 *
 * The stream is server-wide, so events of other sessions on the same server are dropped by id. Chunks
 * arrive split anywhere, so a partial line waits for the next one. A tool's name and its arguments
 * come in separate events (`session.tool.input.started` names it, `session.tool.called` carries the
 * input), joined by the call id.
 */
final class HarnessEventTranslator
{
    /** Cut where it is shown, after the secrets are masked: a value split here would no longer match. */
    public const int MAX_TEXT = 300;

    private string $buffer = '';

    /**
     * @param array<string, string> $toolNames call id => tool name, carried over when the events of one
     *                                         run arrive in separate requests
     */
    public function __construct(
        private readonly string $sessionId,
        private array $toolNames = [],
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function toolNames(): array
    {
        return $this->toolNames;
    }

    /**
     * @return list<HarnessActivity>
     */
    public function feed(string $chunk): array
    {
        $this->buffer .= $chunk;
        $activities = [];

        while (($end = strpos($this->buffer, "\n")) !== false) {
            $line = substr($this->buffer, 0, $end);
            $this->buffer = substr($this->buffer, $end + 1);

            $activity = $this->translate(trim($line));

            if ($activity !== null) {
                $activities[] = $activity;
            }
        }

        return $activities;
    }

    private function translate(string $line): ?HarnessActivity
    {
        if (! str_starts_with($line, 'data:')) {
            return null;
        }

        $event = json_decode(trim(substr($line, 5)), true);

        if (! is_array($event) || self::sessionOf((array) ($event['data'] ?? [])) !== $this->sessionId) {
            return null;
        }

        $data = (array) $event['data'];
        $callId = (string) ($data['id'] ?? '');

        return match ($event['type'] ?? null) {
            'session.tool.input.started' => $this->rememberTool($callId, (string) ($data['name'] ?? '')),
            'session.tool.called' => new HarnessActivity(
                HarnessActivity::TOOL,
                $this->describeCall($this->toolNames[$callId] ?? 'tool', (array) ($data['input'] ?? []))
            ),
            'session.text.ended' => $this->note((string) ($data['text'] ?? '')),
            'session.execution.succeeded' => new HarnessActivity(HarnessActivity::DONE, 'Finished'),
            'session.execution.failed', 'session.execution.interrupted' => new HarnessActivity(HarnessActivity::DONE, 'Stopped'),
            // opencode 2.2 names a permission prompt and a question (a form) this way on its event bus.
            'permission.asked', 'form.created' => new HarnessActivity(HarnessActivity::ATTENTION, 'Waiting for an answer'),
            default => null,
        };
    }

    /**
     * A step event carries the session id at the top of `data`; a question names it one level down
     * (`data.form.sessionID` on 2.2.5, captured live), and so may a permission request.
     *
     * @param array<string, mixed> $data
     */
    private static function sessionOf(array $data): ?string
    {
        if (is_string($data['sessionID'] ?? null)) {
            return $data['sessionID'];
        }

        foreach ($data as $value) {
            if (is_array($value) && is_string($value['sessionID'] ?? null)) {
                return $value['sessionID'];
            }
        }

        return null;
    }

    private function rememberTool(string $callId, string $name): null
    {
        if ($callId !== '' && $name !== '') {
            $this->toolNames[$callId] = $name;
        }

        return null;
    }

    private function note(string $text): ?HarnessActivity
    {
        $text = Str::trimToNull($text);

        return $text === null ? null : new HarnessActivity(HarnessActivity::NOTE, $text);
    }

    /**
     * "browser_navigate https://…" reads; a JSON dump of every argument does not. The first string
     * argument is usually the one that says what is happening (a URL, a command, a search).
     *
     * @param array<string, mixed> $input
     */
    private function describeCall(string $name, array $input): string
    {
        $first = null;

        foreach ($input as $value) {
            if (is_string($value) && trim($value) !== '') {
                $first = $value;

                break;
            }
        }

        return $first === null ? $name : $name . ' ' . preg_replace('/\s+/', ' ', $first);
    }
}
