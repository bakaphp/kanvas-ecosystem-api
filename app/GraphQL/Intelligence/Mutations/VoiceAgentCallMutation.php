<?php

declare(strict_types=1);

namespace App\GraphQL\Intelligence\Mutations;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\Agents\Actions\Voice\PlaceVoiceTestCallAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\RequestedCalls\Actions\RequestCallAction;
use Kanvas\Intelligence\Agents\RequestedCalls\CallRequest;
use Kanvas\Intelligence\Agents\RequestedCalls\CallSubjects;

/**
 * User-guarded mutations (admin UI) that have a voice agent phone someone through the external voice
 * runtime: a one-off TEST call for an agent, and a requested call to a contact (the person page's
 * "Call with AI agent"). Company-scoped to the user's current company.
 */
class VoiceAgentCallMutation
{
    use ResolvesActingContext;

    /**
     * @param array{id: int|string, to_number: string} $args
     *
     * @return array<string, mixed>
     */
    public function placeTestCall(mixed $root, array $args): array
    {
        $ctx = $this->actingContext();
        $agent = Agent::getByIdFromCompanyApp((int) $args['id'], $ctx->company, $ctx->app);

        return new PlaceVoiceTestCallAction($agent, (string) $args['to_number'])->execute();
    }

    /**
     * The signed-in user asks for a call, with the same checks as the agents' request_call tool:
     * without `confirmed` it only previews.
     *
     * @param array{
     *     people_id?: int|string|null,
     *     reason: string,
     *     agent_id?: int|string|null,
     *     subject_type?: ?string,
     *     subject_id?: int|string|null,
     *     confirmed?: ?bool
     * } $args
     *
     * @return array<string, mixed>
     */
    public function requestCall(mixed $root, array $args): array
    {
        $ctx = $this->actingContext();
        $company = $ctx->company instanceof Companies ? $ctx->company : Companies::getById($ctx->company->getId());
        $subject = isset($args['subject_type'], $args['subject_id'])
            ? CallSubjects::find(
                (string) $args['subject_type'],
                (int) $args['subject_id'],
                $ctx->app,
                $company
            )
            : null;

        return new RequestCallAction(new CallRequest(
            requester: $ctx->user,
            app: $ctx->app,
            company: $company,
            reason: (string) $args['reason'],
            peopleId: isset($args['people_id']) ? (int) $args['people_id'] : null,
            // An id or a uuid: the admin addresses agents by uuid, and (int) of one is its leading digits.
            agentId: isset($args['agent_id']) ? (string) $args['agent_id'] : null,
            subject: $subject,
            confirmed: ($args['confirmed'] ?? false) === true,
        ))->execute();
    }
}
