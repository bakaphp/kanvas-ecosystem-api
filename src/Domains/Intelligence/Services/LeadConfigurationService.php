<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Services;

use Baka\Contracts\CompanyInterface;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Kanvas\Companies\Enums\ConfigurationEnum as CompanyConfigurationEnum;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadType;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;

class LeadConfigurationService
{
    public function getStatusSuffix(Lead $lead): string
    {
        if ($lead->closeNotSold()) {
            return 'closed-not-sold';
        }

        if ($lead->closeSold()) {
            return 'closed-sold';
        }

        return '';
    }

    private function findConfigKeyBySuffix(Lead $lead, string $suffix): string
    {
        return $this->configKeyBySuffix($lead->type()->first()?->config ?? [], $suffix);
    }

    /**
     * @param array<string, mixed> $leadTypeConfig
     */
    private function configKeyBySuffix(array $leadTypeConfig, string $suffix): string
    {
        foreach (array_keys($leadTypeConfig) as $key) {
            if ($key === $suffix || str_ends_with((string) $key, '_' . $suffix)) {
                return (string) $key;
            }
        }

        return $suffix;
    }

    /**
     * Stricter than allowsContinuedFollowUp(), where a missing key allows: this asks whether the
     * lead type explicitly turned follow-up on for open leads.
     */
    public function hasContinuedFollowUpActive(LeadType $leadType): bool
    {
        $config = $leadType->config ?? [];
        $key = $this->configKeyBySuffix($config, 'con_fu_active_default');

        return filter_var($config[$key] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    public function getAiModeKey(Lead $lead): string
    {
        return 'ai_mode';
    }

    public function getFollowUpModeKey(Lead $lead): string
    {
        return IntelligenceModeEnum::AI_FOLLOW_UP->value;
    }

    /**
     * A schedule that cannot be read (a bad timezone) counts as open.
     */
    public function isWithinWorkingHours(Lead $lead, ?Carbon $at = null): bool
    {
        try {
            return $lead->company->isWithinWorkingHours($at ?? now());
        } catch (InvalidArgumentException) {
            return true;
        }
    }

    /**
     * The raw AI mode the lead's type sets for this moment of the day (open or closed hours); null
     * when the type sets none.
     */
    public function getLeadTypeAiModeDefault(Lead $lead, ?bool $isWithinWorkingHours = null): mixed
    {
        $isWithinWorkingHours ??= $this->isWithinWorkingHours($lead);
        $typeConfig = $lead->type()->first()?->config ?? [];

        return $typeConfig[$this->getAiModeDefaultKey($lead, $isWithinWorkingHours)] ?? null;
    }

    /**
     * The raw AI mode and follow-up a new lead starts with: its type's defaults, else the company's.
     * Null where neither says.
     *
     * @return array{0: mixed, 1: mixed}
     */
    public function newLeadDefaults(Lead $lead, ?bool $isWithinWorkingHours = null): array
    {
        $typeConfig = $lead->type()->first()?->config ?? [];

        return [
            $this->getLeadTypeAiModeDefault($lead, $isWithinWorkingHours)
                ?? $lead->company->get($this->getAiModeKey($lead)),
            $typeConfig[$this->getFollowUpActiveDefaultKey($lead)]
                ?? $lead->company->get($this->getFollowUpModeKey($lead)),
        ];
    }

    /**
     * A company staffed at night keeps the support-mode wait outside its work hours, for the first
     * message and for replies alike. One place reads the switch so the two cannot disagree.
     */
    public function holdsSupportModeAfterHours(Lead $lead): bool
    {
        return $lead->company->getBool(CompanyConfigurationEnum::SUPPORT_MODE_HOLD_AFTER_HOURS->value);
    }

    /**
     * A lead a person just opened in their CRM: they get the wait to write first, whatever the AI mode
     * and the hour. It ends once that message is sent.
     */
    public function holdsFirstMessage(Lead $lead): bool
    {
        return $lead->get(LeadConfigurationEnum::HOLD_FIRST_MESSAGE->value)
            && ! $lead->get(LeadConfigurationEnum::SENT_FIRST_MESSAGE_AT->value);
    }

    public function getFirstMessageDefaultKey(Lead $lead): string
    {
        return $this->findConfigKeyBySuffix($lead, 'first_fu_active_default');
    }

    /**
     * A lead type switches the first message off only by saying so; one that never set the key sends.
     */
    public function isFirstMessageEnabled(Lead $lead): bool
    {
        $leadTypeConfig = $lead->type()->first()?->config ?? [];
        $key = $this->configKeyBySuffix($leadTypeConfig, 'first_fu_active_default');

        return ! array_key_exists($key, $leadTypeConfig) || (bool) $leadTypeConfig[$key];
    }

    public function getAiModeDefaultKey(Lead $lead, bool $isOpen = true): string
    {
        $suffix = $isOpen ? 'ai_mode_open_default' : 'ai_mode_closed_default';

        return $this->findConfigKeyBySuffix($lead, $suffix);
    }

    public function getFollowUpDefaultKey(Lead $lead): string
    {
        $statusSuffix = $this->getStatusSuffix($lead);

        if ($statusSuffix === 'closed-not-sold') {
            return $this->findConfigKeyBySuffix($lead, 'con_fu_cns_default');
        }

        if ($statusSuffix === 'closed-sold') {
            return $this->findConfigKeyBySuffix($lead, 'con_fu_closed-sold_default');
        }

        return $this->findConfigKeyBySuffix($lead, 'con_fu_active_default');
    }

    public function allowsContinuedFollowUp(Lead $lead): bool
    {
        $config = $lead->type()->first()?->config ?? [];
        if ($config === []) {
            return true;
        }

        $key = $lead->isOpen()
            ? $this->getFollowUpActiveDefaultKey($lead)
            : $this->getFollowUpDefaultKey($lead);

        // Legacy defaults are optional; only an explicit false value vetoes v2.
        return ! array_key_exists($key, $config)
            || filter_var($config[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false;
    }

    /**
     * An unparseable value is treated as unset so a typo in the setting never silences every lead.
     */
    public function getFollowUpStartDate(CompanyInterface $company): ?Carbon
    {
        $value = $company->get(ConfigurationEnum::LEAD_FOLLOW_UP_START_DATE->value);
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (InvalidFormatException) {
            return null;
        }
    }

    public function isCreatedBeforeFollowUpStartDate(Lead $lead): bool
    {
        $startDate = $this->getFollowUpStartDate($lead->company);

        return $startDate !== null && $startDate->greaterThan($lead->created_at);
    }

    /**
     * The minutes a company adds to the stage's follow-up interval while the lead is in support
     * mode, where a person is expected to answer first. Zero for any other mode, and for a value
     * that is not a positive number, so a typo in the setting never holds every lead back.
     */
    public function getFollowUpSupportDelayMinutes(Lead $lead): int
    {
        $value = $lead->company->get(ConfigurationEnum::LEAD_FOLLOW_UP_SUPPORT_DELAY_MINUTES->value);
        if (! is_numeric($value) || (int) $value <= 0) {
            return 0;
        }

        return $lead->isAiSupport() ? (int) $value : 0;
    }

    /**
     * A person turned follow-up on for this lead by hand (ApplyAiModeAction pins it), so the
     * automatic follow-up's admin config — start date, lead-type default — no longer applies to it.
     */
    public function hasManualFollowUp(Lead $lead): bool
    {
        return $lead->isAiFollowUpManual() && $lead->isAiFollowUpEnabled();
    }

    /**
     * Only a person's "on" pins; any "off" clears it, so the row exists only while the pin is
     * active and the fan-out can find pinned leads by name alone.
     */
    public function setManualFollowUp(Lead $lead, bool $enabled): void
    {
        if ($enabled) {
            $lead->set(LeadConfigurationEnum::AI_FOLLOW_UP_IS_MANUAL->value, true);

            return;
        }

        $lead->del(LeadConfigurationEnum::AI_FOLLOW_UP_IS_MANUAL->value);
    }

    public function getFollowUpActiveDefaultKey(Lead $lead): string
    {
        return $this->findConfigKeyBySuffix($lead, 'con_fu_active_default');
    }

    public function getFollowUpClosedNotSoldDefaultKey(Lead $lead): string
    {
        return $this->findConfigKeyBySuffix($lead, 'con_fu_cns_default');
    }

    public function getFollowUpClosedSoldDefaultKey(Lead $lead): string
    {
        return $this->findConfigKeyBySuffix($lead, 'con_fu_closed-sold_default');
    }

    public function getAllDefaultKeys(Lead $lead, bool $isOpen = true): array
    {
        $leadType = $lead->type()->first();
        $leadTypeConfig = $leadType?->config ?? [];

        $aiModeKey = $this->getAiModeDefaultKey($lead, $isOpen);
        $followUpKey = $this->getFollowUpActiveDefaultKey($lead);
        $firstMessageKey = $this->getFirstMessageDefaultKey($lead);

        $isContacted = $lead->hasBeenContacted();
        $firstFollowUpActive = (bool) ($leadTypeConfig[$firstMessageKey] ?? false);

        return [
            'ai_mode' => [
                'key' => $aiModeKey,
                'value' => $leadTypeConfig[$aiModeKey] ?? null,
            ],
            'follow_up' => [
                'key' => $followUpKey,
                'value' => $leadTypeConfig[$followUpKey] ?? null,
            ],
            'first_message' => [
                'key' => $firstMessageKey,
                'value' => $leadTypeConfig[$firstMessageKey] ?? null,
            ],
            'is_contacted' => $isContacted,
            'should_send_first_followup' => ! $isContacted && $firstFollowUpActive,
        ];
    }
}
