<?php

declare(strict_types=1);

namespace App\GraphQL\Intelligence\Mutations;

use App\GraphQL\Intelligence\Queries\Agent\VoiceAgentTwilioQuery;
use Baka\Traits\KanvasJobsTrait;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Intelligence\Agents\Repositories\AgentsRepository;
use Kanvas\Intelligence\Agents\RequestedCalls\Actions\RecordCallOutcomeAction;
use Kanvas\Intelligence\Agents\Services\VoiceRuntimeConfig;
use Nuwave\Lighthouse\Exceptions\AuthorizationException;

/**
 * The voice runtime's call status for a requested call (the call context's `people_id` and
 * `request_ref`). Only calls that end without reaching anyone matter here (busy, no answer,
 * failed): a call that was picked up reports through its transcript, which also tells a voicemail
 * from a conversation. Answering-machine detection (`answered_machine`) is ignored: it fires as the
 * line is answered, before any message is left, and is wrong for a person with a long greeting.
 * Twilio's own status (`twilio_status`) tells busy from no-answer, which the runtime folds into
 * `failed`.
 */
class RequestedCallStatusMutation
{
    use KanvasJobsTrait;

    private const array TWILIO_OUTCOMES = [
        'busy' => RecordCallOutcomeAction::BUSY,
        'no-answer' => RecordCallOutcomeAction::NO_ANSWER,
    ];

    /**
     * @param array{
     *     agent_uuid: string,
     *     people_id: string,
     *     request_ref: string,
     *     status: string,
     *     twilio_status?: string|null
     * } $args
     *
     * @return array{status: 'ignored'|'not_found'|'recorded'} ignored: a status that doesn't end the
     *     call; not_found: no such person or request in the agent's company
     */
    public function record(mixed $root, array $args): array
    {
        // The app key alone is not enough: this tells a company's staff how their call went.
        if (! VoiceRuntimeConfig::acceptsToken(request()->header(VoiceAgentTwilioQuery::TOKEN_HEADER))) {
            throw new AuthorizationException('Only the voice runtime can report requested call status.');
        }

        if ($args['status'] !== 'failed') {
            return ['status' => 'ignored'];
        }

        $agent = AgentsRepository::getByUuidForVoiceRuntime($args['agent_uuid'], app(Apps::class));
        $person = People::query()
            ->whereKey((int) $args['people_id'])
            ->where('companies_id', $agent->companies_id)
            ->where('apps_id', $agent->apps_id)
            ->notDeleted()
            ->first();
        if ($person === null) {
            return ['status' => 'not_found'];
        }

        // A cross-app runtime key resolves agents of other apps: the subject's note and the
        // notification resolve the app from the container.
        $this->overwriteAppService($agent->app);

        $found = new RecordCallOutcomeAction(
            people: $person,
            requestRef: $args['request_ref'],
            outcome: self::TWILIO_OUTCOMES[$args['twilio_status'] ?? ''] ?? RecordCallOutcomeAction::FAILED,
        )->execute();

        return ['status' => $found ? 'recorded' : 'not_found'];
    }
}
