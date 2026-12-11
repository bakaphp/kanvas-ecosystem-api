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
 * compact context (who + recent history) for the voice agent, plus the brief of the requested
 * call it is placing (request_ref). A staff member calling in gets a colleague's context instead
 * (is_staff). Guarded by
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
            agent: $agent,
            phone: (string) $args['phone'],
            peopleId: VoiceAgentCallerMutation::peopleId($args),
            requestRef: $args['request_ref'] ?? null,
            direction: $args['direction'] ?? null,
        )->execute();
    }
}
