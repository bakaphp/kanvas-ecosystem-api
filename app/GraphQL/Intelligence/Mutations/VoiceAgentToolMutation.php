<?php

declare(strict_types=1);

namespace App\GraphQL\Intelligence\Mutations;

use Baka\Traits\KanvasJobsTrait;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Actions\Voice\RunVoiceAgentToolAction;
use Kanvas\Intelligence\Agents\Repositories\AgentsRepository;

/**
 * Voice-agent data plane resolver. Server-to-server (@guardByAppKey) and
 * cross-app aware (via getByUuidForVoiceRuntime): the external voice runtime
 * calls this to execute one of an agent's tools when the LLM makes a function
 * call. Returns the tool's JSON result (Mixed).
 */
class VoiceAgentToolMutation
{
    use KanvasJobsTrait;

    /**
     * @param array{
     *     agent_uuid: string,
     *     tool_name: string,
     *     arguments?: mixed,
     *     caller_number?: ?string,
     *     call_direction?: ?string
     * } $args
     */
    public function run(mixed $root, array $args): mixed
    {
        $app = app(Apps::class);
        $agent = AgentsRepository::getByUuidForVoiceRuntime((string) $args['agent_uuid'], $app);
        // A cross-app runtime key (VOICE_RUNTIME_CROSS_APP) resolves agents of other apps, and the
        // request is bound to the key's app: a tool that creates a row without an app of its own
        // gets the bound one.
        $this->overwriteAppService($agent->app);

        $arguments = $args['arguments'] ?? [];
        if (! is_array($arguments)) {
            $arguments = [];
        }

        return new RunVoiceAgentToolAction(
            agent: $agent,
            toolName: (string) $args['tool_name'],
            arguments: $arguments,
            callerNumber: $args['caller_number'] ?? null,
            callDirection: $args['call_direction'] ?? null,
        )->execute();
    }
}
