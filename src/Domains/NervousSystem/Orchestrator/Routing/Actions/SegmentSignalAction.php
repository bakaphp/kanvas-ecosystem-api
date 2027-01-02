<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Actions;

use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Exceptions\StructuredReadCutOffException;
use Kanvas\Intelligence\Agents\Services\AgentProviderService;
use Kanvas\Intelligence\Agents\Support\StructuredRead;
use Kanvas\NervousSystem\Orchestrator\Signals\DataTransferObject\InboundSignal;

/**
 * Fan-out: split one signal into the DISTINCT topics it covers so each can be routed
 * to a different project. A leadership sync touching three initiatives becomes three segments, each
 * routed independently by RouteSignalAction. A single-topic signal returns ONE segment (the signal
 * whole) — the common case pays nothing extra downstream. Short signals skip the LLM entirely: too
 * small to be multi-topic. Segmentation is by CONTENT (topics), never by attendee — actors stay
 * parent-wide on every segment so the deterministic member-match still works per segment.
 */
class SegmentSignalAction
{
    // Below this a signal is treated as single-topic — not worth an LLM segmentation call.
    private const int MIN_SEGMENTABLE_LENGTH = 1500;
    public const int CONTENT_CHAR_CAP = 12000;
    private const int MAX_SEGMENTS = 6;

    public function __construct(
        private readonly InboundSignal $signal,
        private readonly Apps $app,
    ) {
    }

    /**
     * @return list<InboundSignal> one entry (the original signal) when single-topic; several when fanned out
     */
    public function execute(): array
    {
        if (mb_strlen(trim($this->signal->content)) < self::MIN_SEGMENTABLE_LENGTH) {
            return [$this->signal];
        }

        if (mb_strlen($this->signal->content) <= self::CONTENT_CHAR_CAP) {
            $segments = $this->split($this->signal->content);

            return count($segments) > 1 ? $segments : [$this->signal];
        }

        $topics = [];
        foreach (mb_str_split($this->signal->content, self::CONTENT_CHAR_CAP) as $chunk) {
            foreach ($this->split($chunk) as $part) {
                $key = trim(preg_replace('/[\p{P}\s]+/u', ' ', mb_strtolower($part->title)) ?? '');
                $key = $key !== '' ? $key : $part->title;
                $topics[$key]['title'] ??= trim($part->title);
                $topics[$key]['parts'][] = $part->content;
            }
        }
        if (count($topics) === 1) {
            return [$this->signal];
        }

        $segments = [];
        foreach ($topics as $topic) {
            $segments[] = $this->signal->segment($topic['title'], implode("\n", $topic['parts']), count($segments) + 1);
        }

        return $segments;
    }

    private function split(string $chunk): array
    {
        $read = StructuredRead::of(
            fn ($schema): array => [
                'segments' => $schema->array()
                    ->description('Each DISTINCT topic/workstream the signal covers. ONE segment for a '
                        . 'single-topic signal; several ONLY when clearly separate initiatives are discussed.')
                    ->items($schema->object([
                        'title' => $schema->string()
                            ->description('Short title naming this topic.')
                            ->required(),
                        'content' => $schema->string()
                            ->description('The self-contained portion of the signal about THIS topic.')
                            ->required(),
                    ])),
            ],
            $this->app,
        );

        $response = $read->promptOn(
            AgentProviderService::llmForApp($this->app, AgentProviderService::LIGHT_GEMINI_MODEL),
            $this->buildPrompt($chunk),
            timeout: 220,
        );

        return $this->normalize($response->structured);
    }

    /**
     * @param array<string, mixed> $structured
     *
     * @return list<InboundSignal>
     */
    private function normalize(array $structured): array
    {
        $raw = $structured['segments'] ?? [];
        if (! is_array($raw) || ! array_is_list($raw) || $raw === []) {
            throw new StructuredReadCutOffException(0, 'invalid_segments');
        }
        if (count($raw) > self::MAX_SEGMENTS) {
            throw new StructuredReadCutOffException(0, 'segment_limit');
        }

        $segments = [];
        foreach ($raw as $index => $segment) {
            if (! is_array($segment) || ! is_string($segment['content'] ?? null)
                || ! is_string($segment['title'] ?? null) || trim($segment['content']) === ''
                || trim($segment['title']) === '') {
                throw new StructuredReadCutOffException(0, 'invalid_segments');
            }

            $segments[] = $this->signal->segment($segment['title'], $segment['content'], $index + 1);
        }

        return $segments;
    }

    private function buildPrompt(string $chunk): string
    {
        return "Split this inbound {$this->signal->kind->value} into the DISTINCT topics it covers, so each "
            . "can be routed to the project it belongs to.\n\n"
            . 'A signal about ONE thing yields ONE segment (return it whole). Split into several ONLY when '
            . 'clearly separate initiatives/workstreams are discussed — e.g. a leadership sync covering three '
            . "different projects. NEVER fragment a single topic into pieces.\n\n"
            . "SIGNAL\n"
            . "Title: {$this->signal->title}\n"
            . "Content:\n" . $chunk;
    }
}
