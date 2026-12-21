<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Actions;

use Illuminate\Support\Facades\Cache;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\HarnessEventTranslator;

/**
 * One batch of opencode events a machine's kanvas-agent pushed for a run. Batches arrive in separate
 * requests, so the tool names the translator learns (a tool is named in one event and called in a later
 * one) are carried in the cache between them.
 */
class AbsorbPushedHarnessEventsAction
{
    private const int TOOL_NAMES_TTL_SECONDS = 3600;

    public function __construct(
        private readonly AgentTaskSession $session,
    ) {
    }

    /**
     * @return bool false once nothing should be pushed for this run any more
     */
    public function execute(string $events): bool
    {
        $external = $this->session->external_session_id;

        if ($external === null || ! $this->session->isLive()) {
            return false;
        }

        $key = 'harness-tool-names:' . $this->session->getId();
        $translator = new HarnessEventTranslator($external, (array) Cache::get($key, []));

        new RelayHarnessActivityAction($this->session)->execute($translator->feed($events));
        Cache::put($key, $translator->toolNames(), self::TOOL_NAMES_TTL_SECONDS);

        return true;
    }
}
