<?php

declare(strict_types=1);

namespace App\GraphQL\Intelligence\Queries\Agent;

use App\GraphQL\Intelligence\Mutations\VoiceAgentCallerMutation;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Actions\Voice\BuildVoiceAgentLeadContextAction;
use Kanvas\Intelligence\Agents\Repositories\AgentsRepository;

/**
 * Call context: given the other party's number (and, when Kanvas placed the call for
 * someone, their people_id), resolve the person and their lead if any, and return a
 * compact context (who + recent history) for the voice agent. Guarded by
 * @guardByAppKey (server-to-server) and cross-app aware. Null when nobody matches.
 *
 * @return array<string, mixed>|null
 */
class VoiceAgentLeadContextQuery
{
    public function __invoke(mixed $root, array $args): ?array
    {
        $app = app(Apps::class);
        $agent = AgentsRepository::getByUuidForVoiceRuntime((string) $args['agent_uuid'], $app);

        return new BuildVoiceAgentLeadContextAction(
            $agent,
            (string) $args['phone'],
            VoiceAgentCallerMutation::peopleId($args),
        )->execute();
    }
}
