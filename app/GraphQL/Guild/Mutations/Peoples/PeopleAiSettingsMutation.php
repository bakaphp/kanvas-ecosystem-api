<?php

declare(strict_types=1);

namespace App\GraphQL\Guild\Mutations\Peoples;

use App\GraphQL\Concerns\ResolvesActingContext;
use App\GraphQL\Guild\Queries\Peoples\PeopleLeadStateQuery;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\SingleActiveLead\Actions\SyncPeopleLeadSettingsAction;
use Kanvas\Guild\Leads\SingleActiveLead\Services\CurrentLeadResolver;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Intelligence\Triggers\Actions\ApplyAiModeAction;
use Kanvas\Intelligence\Triggers\Actions\TriggerLeadIntelligenceAction;
use Kanvas\Intelligence\Triggers\Enums\TriggersEnum;

class PeopleAiSettingsMutation
{
    use ResolvesActingContext;

    /**
     * The same triggers a rep fires on a lead, so the change lands, is noted and reaches the agent
     * sessions exactly as it does from the lead page.
     */
    public function set(mixed $root, array $request): array
    {
        $ctx = $this->actingContext();

        /** @var People $people */
        $people = People::getByIdFromCompanyApp((int) $request['people_id'], $ctx->company, $ctx->app);

        foreach ($this->triggersFor($request['input']) as $trigger) {
            // Synced first: a sync can promote a held lead, and the agent sessions told about the
            // change must be the ones of the lead it lands on.
            $current = new SyncPeopleLeadSettingsAction($people)->execute()
                ?? new CurrentLeadResolver()->resolve($people);
            $lead = $current->lead;

            $lead !== null
                ? new TriggerLeadIntelligenceAction($lead, $trigger->value)->execute()
                : new ApplyAiModeAction($people, $trigger->value)->execute();
        }

        return new PeopleLeadStateQuery()($people->refresh());
    }

    /**
     * Mode first: turning the AI off also turns follow-up off, and a follow-up asked for in the same
     * call must come after it.
     *
     * @return list<TriggersEnum>
     */
    private function triggersFor(array $input): array
    {
        $triggers = [];

        if (isset($input['ai_mode'])) {
            $triggers[] = match (IntelligenceModeEnum::tryFrom((string) $input['ai_mode'])) {
                IntelligenceModeEnum::IDLE, IntelligenceModeEnum::OFF => TriggersEnum::MANUAL_OFF,
                IntelligenceModeEnum::SUPPORT => TriggersEnum::MANUAL_SUPPORT,
                IntelligenceModeEnum::FULL_ON => TriggersEnum::MANUAL_FON,
                default => throw new ValidationException('ai_mode must be FULL_ON, SUPPORT or OFF.'),
            };
        }

        if (isset($input['follow_up'])) {
            $triggers[] = $input['follow_up'] ? TriggersEnum::FOLLOW_UP_ON : TriggersEnum::FOLLOW_UP_OFF;
        }

        return $triggers;
    }
}
