<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Concerns;

use Kanvas\Guild\Customers\DataTransferObject\PeopleAiState;
use Kanvas\Guild\Customers\Services\PeopleAiStateService;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Enums\ConfigurationEnum as IntelligenceConfigurationEnum;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;

/**
 * The saved AI settings of a lead, wherever they live: on the person once they own them
 * (PeopleAiStateService), on the lead's own fields otherwise. Read the settings through these, never
 * through `$lead->get('ai_mode')`, or an enrolled person's old lead answers with stale values.
 */
trait HasPeopleAiState
{
    /**
     * Null while the lead's own fields apply: the setting is off, or the person was never enrolled.
     */
    public function peopleAiState(): ?PeopleAiState
    {
        $service = new PeopleAiStateService();

        // The setting is asked first, so a lead with it off never loads the person.
        if (! $service->isEnabled($this->app, $this->company) || $this->people === null) {
            return null;
        }

        return $service->stored($this->people);
    }

    public function getAiModeValue(): ?string
    {
        return $this->peopleAiState()?->aiMode->value ?? $this->get(IntelligenceConfigurationEnum::AI_MODE->value);
    }

    /**
     * Follow-up runs on the person's current lead only, so every other lead of theirs reads as off.
     */
    public function getAiFollowUpValue(): mixed
    {
        $state = $this->peopleAiState();

        if ($state === null) {
            return $this->get(IntelligenceModeEnum::AI_FOLLOW_UP->value);
        }

        return (int) ($state->followUp && $state->currentLeadId === $this->getId());
    }

    public function isAiModeManual(): bool
    {
        return $this->peopleAiState()?->aiModeManual ?? (bool) $this->get(ConfigurationEnum::AI_MODE_IS_MANUAL->value);
    }

    public function isAiFollowUpManual(): bool
    {
        return $this->peopleAiState()?->followUpManual
            ?? (bool) $this->get(ConfigurationEnum::AI_FOLLOW_UP_IS_MANUAL->value);
    }
}
