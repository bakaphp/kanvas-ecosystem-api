<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\SingleActiveLead;

use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Intelligence\FollowUp\Enums\FollowUpValueEnum;

/**
 * AI Mode and Follow-Up as the person holds them. Every reader (the reply guard, follow-up, first
 * outreach) still reads the lead, so the person's values are written through to their leads: the
 * current one carries them as they are, a held one carries the mode with follow-up off, so a
 * submission waiting behind the current lead is never chased on its own.
 */
final class PeopleAiSettings
{
    private const array LEAD_KEYS = [
        ConfigurationEnum::AI_MODE->value,
        LeadConfigurationEnum::AI_MODE_IS_MANUAL->value,
        IntelligenceModeEnum::AI_FOLLOW_UP->value,
        LeadConfigurationEnum::AI_FOLLOW_UP_IS_MANUAL->value,
    ];

    public function __construct(
        private readonly People $people,
    ) {
    }

    public function aiMode(): ?string
    {
        $mode = $this->people->get(ConfigurationEnum::AI_MODE->value);

        return $mode === null || $mode === '' ? null : (string) $mode;
    }

    public function followUp(): ?bool
    {
        $value = $this->people->get(IntelligenceModeEnum::AI_FOLLOW_UP->value);

        return $value === null || $value === '' ? null : filter_var($value, FILTER_VALIDATE_BOOL);
    }

    public function isManual(): bool
    {
        return (bool) $this->people->get(LeadConfigurationEnum::AI_MODE_IS_MANUAL->value)
            || (bool) $this->people->get(LeadConfigurationEnum::AI_FOLLOW_UP_IS_MANUAL->value);
    }

    /**
     * @return array{ai_mode: string|null, follow_up: bool|null, was_manual: bool}
     */
    public function snapshot(): array
    {
        return [
            'ai_mode' => $this->aiMode(),
            'follow_up' => $this->followUp(),
            'was_manual' => $this->isManual(),
        ];
    }

    /**
     * The settings a lead carries today become the person's. Used once, the first time a person is
     * seen with the switch on, so turning it on never changes anyone's mode.
     */
    public function adoptFrom(Lead $lead): void
    {
        foreach (self::LEAD_KEYS as $key) {
            $this->write($this->people, $key, $lead->get($key));
        }
    }

    /**
     * A brand-new lead has had nothing set on it yet: there is nothing to adopt.
     */
    public static function leadCarriesSettings(Lead $lead): bool
    {
        return $lead->get(ConfigurationEnum::AI_MODE->value) !== null
            || $lead->get(IntelligenceModeEnum::AI_FOLLOW_UP->value) !== null;
    }

    /**
     * The dealer's defaults replace whatever was there, and a rep's pin goes with it.
     */
    public function applyDefaults(?string $aiMode, ?FollowUpValueEnum $followUp): void
    {
        $this->write($this->people, ConfigurationEnum::AI_MODE->value, $aiMode);
        $this->write($this->people, LeadConfigurationEnum::AI_MODE_IS_MANUAL->value, null);
        $this->write($this->people, IntelligenceModeEnum::AI_FOLLOW_UP->value, $followUp?->value);
        $this->write($this->people, LeadConfigurationEnum::AI_FOLLOW_UP_IS_MANUAL->value, null);
    }

    public function mirrorOnto(CurrentLead $current): void
    {
        $mode = $this->people->get(ConfigurationEnum::AI_MODE->value);
        $modePin = $this->people->get(LeadConfigurationEnum::AI_MODE_IS_MANUAL->value);

        if ($current->lead !== null) {
            $this->writeOnLead(
                $current->lead,
                $mode,
                $modePin,
                $this->people->get(IntelligenceModeEnum::AI_FOLLOW_UP->value),
                $this->people->get(LeadConfigurationEnum::AI_FOLLOW_UP_IS_MANUAL->value)
            );
        }

        foreach ($current->held as $held) {
            $this->writeOnLead(
                $held,
                $mode,
                $modePin,
                FollowUpValueEnum::OFF()->value,
                null
            );
        }
    }

    private function writeOnLead(
        Lead $lead,
        mixed $mode,
        mixed $modePin,
        mixed $followUp,
        mixed $followUpPin
    ): void {
        $this->write($lead, ConfigurationEnum::AI_MODE->value, $mode);
        $this->write($lead, LeadConfigurationEnum::AI_MODE_IS_MANUAL->value, $modePin);
        $this->write($lead, IntelligenceModeEnum::AI_FOLLOW_UP->value, $followUp);
        $this->write($lead, LeadConfigurationEnum::HAS_FOLLOW_UP->value, $followUp);
        $this->write($lead, LeadConfigurationEnum::AI_FOLLOW_UP_IS_MANUAL->value, $followUpPin);
    }

    /**
     * Only a real change is written: a sync runs before every reply, and most find nothing to do.
     */
    private function write(People|Lead $entity, string $key, mixed $value): void
    {
        $value = $value === '' || $value === false ? null : $value;
        $current = $entity->get($key);
        $current = $current === '' || $current === false ? null : $current;

        if ($current === null ? $value === null : $value !== null && (string) $current === (string) $value) {
            return;
        }

        $value === null ? $entity->del($key) : $entity->set($key, $value);
    }
}
