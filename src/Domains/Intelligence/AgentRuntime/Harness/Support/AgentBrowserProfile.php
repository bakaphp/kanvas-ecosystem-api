<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Support;

use Baka\Support\Str;
use Kanvas\Intelligence\Agents\Models\Agent;

/**
 * The one switch that gives an agent a browser: the Chrome profile directory (`Default`, `Profile 1`)
 * on its host machine, as an agent custom field. Set → its runtime sessions get the browser and the
 * agent gets `run_browser_job`; unset → neither. A person logs that profile in to the sites and installs
 * the Playwright extension once, by hand; Kanvas attaches to the running Chrome and never starts it.
 */
final class AgentBrowserProfile
{
    public const string FIELD = 'CODING_BROWSER_PROFILE';

    public static function of(Agent $agent): ?string
    {
        return Str::trimToNull((string) $agent->get(self::FIELD));
    }
}
