<?php

declare(strict_types=1);

namespace App\GraphQL\Guild\Queries;

use Kanvas\Guild\Customers\DataTransferObject\PeopleAiState;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleAiStateService;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;

class PeopleAiStateQuery
{
    public function get(People $people): ?array
    {
        $state = $people->aiState();

        return $state !== null ? $this->present($people, $state) : null;
    }

    /**
     * The `PeopleAiState` GraphQL type. `aiMode` is the mode in effect right now (a stop request
     * and the lead type's open/closed-hours default included), not the saved one, so the screen
     * never disagrees with what the agent does. It and the lead are closures so a list of people
     * that selects neither runs no lead query.
     */
    public function present(People $people, PeopleAiState $state): array
    {
        return [
            'revision' => $state->revision,
            'context' => $state->context->value,
            'aiMode' => fn (): string => new PeopleAiStateService()->effectiveMode($state, $people)->value,
            'followUp' => $state->followUp,
            'currentLead' => fn (): ?Lead => LeadsRepository::getPeopleAiStateLead($people, $state),
        ];
    }
}
