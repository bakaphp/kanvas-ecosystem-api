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
    private const int MAX_TEXT = 300;

    private string $buffer = '';

    /** @var array<string, string> call id => tool name */
    private array $toolNames = [];

    public function __construct(
        private readonly string $sessionId,
    ) {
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

        if (! is_array($event) || ($event['data']['sessionID'] ?? null) !== $this->sessionId) {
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
            default => null,
        };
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

        return $text === null ? null : new HarnessActivity(HarnessActivity::NOTE, Str::limit($text, self::MAX_TEXT));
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

        $text = $first === null ? $name : $name . ' ' . preg_replace('/\s+/', ' ', $first);

        return Str::limit((string) $text, self::MAX_TEXT);
    }
}
