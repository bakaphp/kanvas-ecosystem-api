<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Triggers\Actions;

use Exception;
use Kanvas\Guild\Customers\Actions\RecordPeopleNoteAction;
use Kanvas\Guild\Customers\Events\PeopleUpdateEvent;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Actions\RecordLeadNoteAction;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Guild\Leads\SingleActiveLead\Actions\SyncPeopleLeadSettingsAction;
use Kanvas\Guild\Leads\SingleActiveLead\CurrentLead;
use Kanvas\Guild\Leads\SingleActiveLead\PeopleAiSettings;
use Kanvas\Guild\Leads\SingleActiveLead\SingleActiveLead;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Intelligence\FollowUp\Enums\FollowUpValueEnum;
use Kanvas\Intelligence\Services\LeadConfigurationService;
use Kanvas\Intelligence\Support\UnrespondedLeadAgentMessageCache;
use Kanvas\Intelligence\Triggers\Enums\TriggersEnum;

use function Sentry\captureException;

/**
 * What an AI trigger means for the AI mode. The mode is the person's as much as the lead's: a
 * conversation is held with the person, so applied to either one it lands on the person and on
 * their active lead.
 */
class ApplyAiModeAction
{
    protected ?Lead $lead;
    protected ?People $people;
    protected bool $notesOnPerson = false;

    /**
     * @param Lead|People $entity a person stands for their active lead; one with no active lead
     *                            keeps the mode on their own record
     */
    public function __construct(
        Lead|People $entity,
        protected int $triggerType,
    ) {
        $this->lead = $entity instanceof Lead ? $entity : LeadsRepository::getPeopleActiveLead($entity);
        $this->people = $entity instanceof People ? $entity : $entity->people;
    }

    public function execute(): array
    {
        if ($this->people !== null && SingleActiveLead::isEnabledFor($this->people)) {
            return $this->applyToPerson();
        }

        if ($this->lead === null) {
            return $this->applyToPeopleWithoutLead();
        }

        $configService = new LeadConfigurationService();
        $aiModeKey = $configService->getAiModeKey($this->lead);
        $followUpKey = $configService->getFollowUpModeKey($this->lead);

        $previousMode = $this->lead->get($aiModeKey);
        $previousFollowUp = $this->lead->get($followUpKey);
        $this->applyTrigger();
        $currentMode = $this->lead->get($aiModeKey);
        $currentFollowUp = $this->lead->get($followUpKey);

        $this->replicateOnPeople();

        // Only a mode a person picked is noted: a new lead landing on its default is not news.
        if ($currentMode !== $previousMode && TriggersEnum::tryFrom($this->triggerType)?->isManual()) {
            $this->logModeChangeNote($currentMode);
        }

        if ($currentFollowUp !== $previousFollowUp) {
            $this->logFollowUpChangeNote($currentFollowUp);
        }

        return $this->result(
            $previousMode,
            $previousFollowUp,
            $currentMode,
            $currentFollowUp
        );
    }

    /**
     * Single Active Lead: the settings are the person's. A lead's own life (new, closed, sold) only
     * asks whether the person's current lead changed. A choice lands on the person and their current
     * lead, whichever lead it was made from, and is noted on the person.
     */
    protected function applyToPerson(): array
    {
        $settings = new PeopleAiSettings($this->people);
        $previous = $settings->snapshot();
        $trigger = TriggersEnum::tryFrom($this->triggerType);
        $sync = new SyncPeopleLeadSettingsAction($this->people);

        $isFollowUpChoice = in_array($trigger, [
            TriggersEnum::FOLLOW_UP_ON,
            TriggersEnum::FOLLOW_UP_OFF,
        ], true);

        if (! $trigger?->isManual() && ! $isFollowUpChoice) {
            $sync->execute();

            return $this->personResult($previous, $settings);
        }

        // Under the sync's lock: a sync landing between the two could reset the settings for a new
        // lead, and this choice would then copy the old lead's values back over them. The snapshot is
        // retaken there too, so a change that landed while waiting is what this one is compared with.
        $result = null;
        $sync->execute(function (CurrentLead $current) use ($trigger, $settings, &$result): void {
            $result = $this->applyChoice(
                $current,
                $trigger,
                $settings,
                $settings->snapshot()
            );
        });

        return $result ?? $this->personResult($previous, $settings);
    }

    /**
     * @param array{ai_mode: string|null, follow_up: bool|null, was_manual: bool} $previous
     */
    protected function applyChoice(
        CurrentLead $current,
        TriggersEnum $trigger,
        PeopleAiSettings $settings,
        array $previous
    ): array {
        $this->notesOnPerson = true;
        $this->lead = $current->lead;

        if ($this->lead === null) {
            $result = $this->applyToPeopleWithoutLead();

            if ($result['changed']) {
                $this->logModeChangeNote((string) $result['mods_current']['ai_mode']);
            }

            PeopleUpdateEvent::dispatch($this->people);

            return $result;
        }

        $this->applyTrigger();
        $settings->adoptFrom($this->lead);
        $settings->mirrorOnto($current);

        $result = $this->personResult($previous, $settings);

        if ($result['changed'] && $trigger->isManual()) {
            $this->logModeChangeNote((string) $settings->aiMode());
        }

        if ($previous['follow_up'] !== $settings->followUp()) {
            $this->logFollowUpChangeNote($settings->followUp());
        }

        PeopleUpdateEvent::dispatch($this->people);

        return $result;
    }

    /**
     * @param array{ai_mode: string|null, follow_up: bool|null, was_manual: bool} $previous
     */
    protected function personResult(array $previous, PeopleAiSettings $settings): array
    {
        return $this->result(
            $previous['ai_mode'],
            $previous['follow_up'],
            $settings->aiMode(),
            $settings->followUp()
        );
    }

    protected function result(
        mixed $previousMode,
        mixed $previousFollowUp,
        mixed $currentMode,
        mixed $currentFollowUp
    ): array {
        return [
            'changed' => $currentMode !== $previousMode,
            'mods_previous' => [
                'ai_mode' => $previousMode,
                'ai_follow_up' => $previousFollowUp,
            ],
            'mods_current' => [
                'ai_mode' => $currentMode,
                'ai_follow_up' => $currentFollowUp,
            ],
        ];
    }

    /**
     * Only a mode a person chose by hand is kept: every other trigger reads a lead (its type's
     * default, its status) and there is none. Follow-up is the lead's alone.
     */
    protected function applyToPeopleWithoutLead(): array
    {
        $previousMode = $this->people->get(ConfigurationEnum::AI_MODE->value);
        $manualMode = TriggersEnum::tryFrom($this->triggerType)?->manualMode();

        if ($manualMode !== null) {
            $this->people->set(LeadConfigurationEnum::AI_MODE_IS_MANUAL->value, true);
            $this->people->set(ConfigurationEnum::AI_MODE->value, $manualMode->value);
        }

        $currentMode = $manualMode?->value ?? $previousMode;

        return $this->result(
            previousMode: $previousMode,
            previousFollowUp: null,
            currentMode: $currentMode,
            currentFollowUp: null,
        );
    }

    /**
     * The person carries the mode of their active lead and its manual pin, never an older lead's:
     * a closed opportunity does not speak for the person once a newer one is open.
     */
    protected function replicateOnPeople(): void
    {
        if ($this->people === null) {
            return;
        }

        $activeLead = LeadsRepository::getPeopleActiveLead($this->people);

        if ($activeLead !== null && ! $activeLead->is($this->lead)) {
            return;
        }

        $aiMode = $this->lead->get(new LeadConfigurationService()->getAiModeKey($this->lead));

        if ($aiMode !== null && $this->people->get(ConfigurationEnum::AI_MODE->value) !== $aiMode) {
            $this->people->set(ConfigurationEnum::AI_MODE->value, $aiMode);
        }

        // The pin is mirrored both ways: left standing from an older lead, it would silence the
        // person on a new lead nobody switched off.
        $isPinned = (bool) $this->lead->get(LeadConfigurationEnum::AI_MODE_IS_MANUAL->value);

        if ((bool) $this->people->get(LeadConfigurationEnum::AI_MODE_IS_MANUAL->value) !== $isPinned) {
            $this->people->set(LeadConfigurationEnum::AI_MODE_IS_MANUAL->value, $isPinned);
        }
    }

    protected function applyTrigger(): void
    {
        match ($this->triggerType) {
            TriggersEnum::NEW_LEAD->value => $this->applyNewLead(),
            TriggersEnum::AI_TAKEOVER->value => null,
            TriggersEnum::HUMAN_HANDOFF->value => null,
            TriggersEnum::HUMAN_TAKEOVER->value => null,
            TriggersEnum::HANDOFF->value => null,
            TriggersEnum::MANUAL_OFF->value => $this->applyManualOff(),
            TriggersEnum::MANUAL_SUPPORT->value => $this->applyManualMode(IntelligenceModeEnum::SUPPORT->value),
            TriggersEnum::MANUAL_FON->value => $this->applyManualFullOn(),
            TriggersEnum::FOLLOW_UP_ON->value => $this->applyManualFollowUpOn(),
            TriggersEnum::FOLLOW_UP_OFF->value => $this->setFollowUp(FollowUpValueEnum::OFF()),
            TriggersEnum::CLOSE_LEAD->value => $this->closeLead(),
            TriggersEnum::SOLD_LEAD->value => $this->soldLead(),
            default => null,
        };
    }

    protected function applyManualMode(string $aiMode): void
    {
        $this->lead->set(LeadConfigurationEnum::AI_MODE_IS_MANUAL->value, true);
        $this->setMode($aiMode);
    }

    public function closeLead(): void
    {
        $this->applyDefaultFollowUp(new LeadConfigurationService()->getFollowUpClosedNotSoldDefaultKey($this->lead));
    }

    public function soldLead(): void
    {
        $this->applyDefaultFollowUp(new LeadConfigurationService()->getFollowUpClosedSoldDefaultKey($this->lead));
    }

    protected function applyDefaultFollowUp(string $defaultKey): void
    {
        $followUp = new LeadConfigurationService()->defaultFollowUp($this->lead, $defaultKey);

        if ($followUp !== null) {
            $this->setFollowUp($followUp);
        }
    }

    protected function applyNewLead(): void
    {
        $configService = new LeadConfigurationService();
        $aiModeKey = $configService->getAiModeKey($this->lead);

        if ($this->lead->get($aiModeKey) === IntelligenceModeEnum::IDLE->value) {
            return;
        }

        $isOpen = $configService->isWithinWorkingHours($this->lead->company);
        $aiModeValue = $configService->defaultAiMode($this->lead, $isOpen);
        $this->applyDefaultFollowUp($configService->getFollowUpActiveDefaultKey($this->lead));

        if ($aiModeValue !== null) {
            $this->setMode($aiModeValue);
        }
        $this->lead->set('first_followup', $configService->getAllDefaultKeys($this->lead, $isOpen));

        match ($configService->getStatusSuffix($this->lead)) {
            'closed-sold' => $this->soldLead(),
            'closed-not-sold' => $this->closeLead(),
            default => null,
        };
    }

    protected function applyManualOff(): void
    {
        $this->applyManualMode(IntelligenceModeEnum::IDLE->value);
        $this->setFollowUp(FollowUpValueEnum::OFF());
    }

    protected function applyManualFullOn(): void
    {
        $this->lead->set(LeadConfigurationEnum::AI_MODE_IS_MANUAL->value, true);
        $this->setMode(IntelligenceModeEnum::FULL_ON->value);
        $this->applyManualFollowUpOn();

        try {
            foreach ($this->lead->socialChannels as $channel) {
                UnrespondedLeadAgentMessageCache::clear($this->lead, $channel);
            }
        } catch (Exception $e) {
            captureException($e);
        }
    }

    protected function setMode(string $aiMode): void
    {
        $aiModeKey = new LeadConfigurationService()->getAiModeKey($this->lead);

        $this->lead->set($aiModeKey, $aiMode);
    }

    /**
     * A person turning follow-up on pins it, like a manual AI mode: the company's follow-up start
     * date and the lead type's default are admin config for the automatic follow-up and no longer
     * hold the lead back (LeadFollowUpEligibilityService). Turning it off, by hand or not, clears it.
     */
    protected function applyManualFollowUpOn(): void
    {
        $this->setFollowUp(FollowUpValueEnum::ON());
        new LeadConfigurationService()->setManualFollowUp($this->lead, true);
    }

    protected function setFollowUp(FollowUpValueEnum $followUpValue)
    {
        $configService = new LeadConfigurationService();
        $this->lead->set($configService->getFollowUpModeKey($this->lead), $followUpValue->value);
        $this->lead->set(LeadConfigurationEnum::HAS_FOLLOW_UP->value, $followUpValue->value);

        if ($followUpValue->equals(FollowUpValueEnum::OFF())) {
            $configService->setManualFollowUp($this->lead, false);
        }
    }

    protected function logModeChangeNote(string $newMode): void
    {
        $agentName = $this->lead?->aiSession()->with('agent.user')->first()?->agent?->user?->firstname ?? 'Sally';

        $this->logSystemNote($agentName . ' Mode set to ' . $newMode);
    }

    protected function logFollowUpChangeNote(mixed $currentFollowUp): void
    {
        $label = $currentFollowUp ? 'Follow-up enabled' : 'Follow-up disabled';
        $this->logSystemNote($label);
    }

    protected function logSystemNote(string $noteContent): void
    {
        if ($this->notesOnPerson) {
            new RecordPeopleNoteAction($this->people)->recordAiControl($noteContent);

            return;
        }

        new RecordLeadNoteAction($this->lead)->recordAiControl($noteContent);
    }
}
