<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\ConversationReview\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentVersion;

/**
 * The prompt an agent had when it wrote a message, which is the one to judge that message by.
 */
final class AgentPromptService
{
    public static function at(Agent $agent, Carbon $moment): string
    {
        // A version holds the wording an edit replaced, so the first edit after the moment has what was in use.
        $wording = self::editsAfter($agent, $moment)->reduce(
            fn (array $found, AgentVersion $version): array => $found
                + array_intersect_key((array) $version->config, array_flip(Agent::PROMPT_FIELDS)),
            []
        );
        $then = (clone $agent)->forceFill($wording);

        // The role sections are what the agent reads; an older one may only have the fields they come from.
        return implode("\n\n", array_filter(array_map(
            fn (string $section): string => $then->roleSection($section, "\n"),
            ['background', 'steps', 'output']
        ))) ?: $then->personaPrompt();
    }

    public static function changedAfter(Agent $agent, Carbon $moment): ?Carbon
    {
        return self::editsAfter($agent, $moment)->last()?->created_at;
    }

    /**
     * The same for every message written with the same prompt. The row holds the wording that edit replaced, so
     * read the prompt itself with at(). Null before the first edit.
     */
    public static function lastEditIdBefore(Agent $agent, Carbon $moment): ?int
    {
        return $agent->versions()
            ->where('is_deleted', 0)
            ->where('created_at', '<=', $moment)
            ->max('id');
    }

    /**
     * @return Collection<int, AgentVersion> oldest first
     */
    private static function editsAfter(Agent $agent, Carbon $moment): Collection
    {
        return $agent->versions()
            ->where('is_deleted', 0)
            ->where('created_at', '>', $moment)
            ->orderBy('id')
            ->get();
    }
}
