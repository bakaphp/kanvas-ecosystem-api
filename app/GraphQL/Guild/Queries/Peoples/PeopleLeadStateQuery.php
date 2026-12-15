<?php

declare(strict_types=1);

namespace App\GraphQL\Guild\Queries\Peoples;

use Baka\Support\Str;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Guild\Leads\SingleActiveLead\Actions\SyncPeopleLeadSettingsAction;
use Kanvas\Guild\Leads\SingleActiveLead\AiSettingsStamp;
use Kanvas\Guild\Leads\SingleActiveLead\Enums\LeadContextEnum;
use Kanvas\Guild\Leads\SingleActiveLead\PeopleAiSettings;
use Kanvas\Guild\Leads\SingleActiveLead\Services\CurrentLeadResolver;

/**
 * Reading the state brings it up to date first, so a client never draws settings about to reset.
 */
class PeopleLeadStateQuery
{
    public function __invoke(People $people): array
    {
        $current = new SyncPeopleLeadSettingsAction($people)->execute();
        $enabled = $current !== null;
        $current ??= new CurrentLeadResolver()->resolve($people);

        $settings = new PeopleAiSettings($people);
        $stamp = AiSettingsStamp::of($people);
        $following = $enabled && $current->context === LeadContextEnum::NO_LEAD
            ? LeadsRepository::getPeopleParticipantActiveLead($people)
            : null;

        return [
            'singleActiveLead' => $enabled,
            'context' => $current->context->value,
            'currentLead' => $current->lead,
            'heldLeads' => $current->held->all(),
            'followingLead' => $following,
            'aiSettings' => [
                'aiMode' => $settings->aiMode(),
                'followUp' => $settings->followUp(),
                'source' => $settings->isManual() ? 'manual' : 'default',
                'setForLead' => $stamp?->lead($people),
                'setAt' => Str::trimToNull($stamp?->setAt),
            ],
        ];
    }
}
