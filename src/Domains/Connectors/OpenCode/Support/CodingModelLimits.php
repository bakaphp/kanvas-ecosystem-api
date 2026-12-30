<?php

declare(strict_types=1);

namespace Kanvas\Connectors\OpenCode\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Kanvas\Intelligence\Agents\Models\Agent;

/**
 * The subscription models an agent has used up, each until its plan resets, so the next job starts on one that
 * still answers.
 */
final class CodingModelLimits
{
    public static function remember(Agent $agent, string $model, Carbon $until): void
    {
        if ($until->isFuture()) {
            Cache::put(self::key($agent, $model), $until->getTimestamp(), $until);
        }
    }

    public static function until(Agent $agent, string $model): ?Carbon
    {
        $until = Cache::get(self::key($agent, $model));

        return $until === null ? null : Carbon::createFromTimestamp((int) $until);
    }

    private static function key(Agent $agent, string $model): string
    {
        return 'coding-model-limit:' . $agent->getId() . ':' . $model;
    }
}
