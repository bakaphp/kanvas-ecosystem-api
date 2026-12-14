<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Contracts;

/**
 * A tool that only means something to an agent with a browser on its machine
 * (`AgentBrowserProfile`). `MergesRegisteredTools` drops it for every other agent, so a catalog grant
 * cannot offer browser work the agent has no browser for.
 */
interface RequiresAgentBrowser
{
}
