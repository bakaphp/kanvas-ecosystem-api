<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Actions;

use Baka\Support\Str;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\MemoryCategoryEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\CodingRepositoryMemory;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\HandoffJson;

/**
 * Turns a finished session's handoff into individual memories about the repository.
 *
 * The handoff is a record of one run and ages out; a memory is a claim about the codebase that should
 * outlive it. Splitting them is what lets the fiftieth session still benefit from the first without
 * carrying forty-nine transcripts.
 *
 * Nothing here calls a model. The handoff is already structured JSON — asking an LLM to re-read its own
 * structured output would cost a turn to learn nothing.
 */
class ExtractSessionMemoriesAction
{
    private const int MAX_PER_SESSION = 12;
    private const int MIN_LENGTH = 12;
    private const string DUPLICATE_ENTRY = '1062';

    public function __construct(
        private readonly AgentTaskSession $session,
    ) {
    }

    /**
     * @return list<CodingRepositoryMemory>
     */
    public function execute(): array
    {
        $repoSlug = Str::trimToNull($this->session->repo_slug);
        $handoff = Str::trimToNull((string) $this->session->handoff);

        // Without a repository there is nothing for a memory to be *about* — a lesson from an anonymous
        // scratch directory has nowhere useful to apply.
        if ($repoSlug === null || $handoff === null) {
            return [];
        }

        $claims = $this->dedupe($this->claimsFrom($handoff));
        $stored = [];

        foreach (array_slice($claims, 0, self::MAX_PER_SESSION) as $claim) {
            $memory = $this->remember($repoSlug, $claim['category'], $claim['content']);

            if ($memory !== null) {
                $stored[] = $memory;
            }
        }

        return $stored;
    }

    /**
     * A handoff that lists the same sentence under two headings would otherwise spend the budget twice
     * and report two memories where one was stored.
     *
     * @param list<array{category: MemoryCategoryEnum, content: string}> $claims
     * @return list<array{category: MemoryCategoryEnum, content: string}>
     */
    private function dedupe(array $claims): array
    {
        $seen = [];
        $unique = [];

        foreach ($claims as $claim) {
            $hash = CodingRepositoryMemory::hashFor($claim['content']);

            if (isset($seen[$hash])) {
                continue;
            }

            $seen[$hash] = true;
            $unique[] = $claim;
        }

        return $unique;
    }

    /**
     * @return list<array{category: MemoryCategoryEnum, content: string}>
     */
    private function claimsFrom(string $handoff): array
    {
        $decoded = HandoffJson::decode($handoff);

        if ($decoded === null) {
            return [];
        }

        $claims = [];

        foreach ($this->strings($decoded['gotchas'] ?? null) as $text) {
            $claims[] = ['category' => MemoryCategoryEnum::GOTCHA, 'content' => $text];
        }

        foreach ($this->strings($decoded['architecture'] ?? null) as $text) {
            $claims[] = ['category' => MemoryCategoryEnum::ARCHITECTURE, 'content' => $text];
        }

        foreach ($this->strings($decoded['conventions'] ?? null) as $text) {
            $claims[] = ['category' => MemoryCategoryEnum::CONVENTION, 'content' => $text];
        }

        // Decisions carry their reasoning, and the reasoning is the part worth keeping: "we did X"
        // without "because Y" reads as an instruction to the next agent rather than as context.
        foreach ($this->decisions($decoded['decisions'] ?? null) as $text) {
            $claims[] = ['category' => MemoryCategoryEnum::DECISION, 'content' => $text];
        }

        return $claims;
    }

    /**
     * @return list<string>
     */
    private function strings(mixed $value): array
    {
        if (is_string($value)) {
            $value = [$value];
        }

        if (! is_array($value)) {
            return [];
        }

        $texts = [];

        foreach ($value as $entry) {
            if (! is_string($entry)) {
                continue;
            }

            $text = Str::trimToNull($entry);

            if ($text !== null && mb_strlen($text) >= self::MIN_LENGTH) {
                $texts[] = $text;
            }
        }

        return $texts;
    }

    /**
     * @return list<string>
     */
    private function decisions(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $texts = [];

        foreach ($value as $entry) {
            if (is_string($entry)) {
                $texts = [...$texts, ...$this->strings($entry)];

                continue;
            }

            if (! is_array($entry)) {
                continue;
            }

            $what = Str::trimToNull((string) ($entry['what'] ?? ''));
            $why = Str::trimToNull((string) ($entry['why'] ?? ''));

            if ($what === null) {
                continue;
            }

            $texts[] = $why === null ? $what : $what . ' — ' . $why;
        }

        return $texts;
    }

    /**
     * The same lesson is reported on nearly every run, so a repeat bumps a counter instead of adding a
     * row. How often something is independently rediscovered is also the best confidence signal
     * available without asking anyone to grade it.
     */
    private function remember(string $repoSlug, MemoryCategoryEnum $category, string $content): ?CodingRepositoryMemory
    {
        $hash = CodingRepositoryMemory::hashFor($content);

        /** @var CodingRepositoryMemory|null $existing */
        $existing = CodingRepositoryMemory::query()
            ->fromApp($this->session->app)
            ->fromCompany($this->session->company)
            ->forRepo($repoSlug)
            ->where('content_hash', $hash)
            ->first();

        if ($existing !== null) {
            $existing->times_reported++;
            $existing->last_reported_at = Carbon::now();
            $existing->saveOrFail();

            return $existing;
        }

        try {
            return $this->insert($repoSlug, $category, $content, $hash);
        } catch (QueryException $e) {
            // Another session on the same repository stored the identical lesson between the lookup and
            // the insert. The unique index is what makes that safe; losing the race is not an error.
            if (! str_contains($e->getMessage(), self::DUPLICATE_ENTRY)) {
                throw $e;
            }

            return $this->bumpExisting($repoSlug, $hash);
        }
    }

    private function insert(
        string $repoSlug,
        MemoryCategoryEnum $category,
        string $content,
        string $hash
    ): CodingRepositoryMemory {
        $memory = new CodingRepositoryMemory();
        $memory->apps_id = $this->session->apps_id;
        $memory->companies_id = $this->session->companies_id;
        $memory->repo_slug = $repoSlug;
        $memory->agent_id = $this->session->agent_id;
        $memory->source_session_id = $this->session->getId();
        $memory->category = $category->value;
        $memory->content = $content;
        $memory->content_hash = $hash;
        $memory->status = CodingRepositoryMemory::STATUS_ACTIVE;
        $memory->times_reported = 1;
        $memory->last_reported_at = Carbon::now();
        $memory->saveOrFail();

        return $memory;
    }

    private function bumpExisting(string $repoSlug, string $hash): ?CodingRepositoryMemory
    {
        /** @var CodingRepositoryMemory|null $existing */
        $existing = CodingRepositoryMemory::query()
            ->fromApp($this->session->app)
            ->fromCompany($this->session->company)
            ->forRepo($repoSlug)
            ->where('content_hash', $hash)
            ->first();

        if ($existing === null) {
            return null;
        }

        $existing->times_reported++;
        $existing->last_reported_at = Carbon::now();
        $existing->saveOrFail();

        return $existing;
    }
}
