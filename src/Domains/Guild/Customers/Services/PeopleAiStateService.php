<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Services;

use Baka\Contracts\CompanyInterface;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\DataTransferObject\PeopleAiState;
use Kanvas\Guild\Customers\Enums\PeopleAiContextEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Guild\Leads\Services\NotifyLeadStakeholdersService;
use Kanvas\Intelligence\Enums\ConfigurationEnum as IntelligenceConfigurationEnum;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Intelligence\Services\LeadConfigurationService;
use Kanvas\Users\Models\Users;

/**
 * AI Mode and Follow-Up owned by the person instead of each lead, where the
 * `guild_people_owned_ai_state` setting is on: for one company, or for every company of an app.
 * Reads go through read(); the only writer is UpdatePeopleAiStateAction.
 */
final class PeopleAiStateService
{
    public const string FLAG = 'guild_people_owned_ai_state';

    /**
     * Company settings, each `{"ai_mode": "IDLE", "ai_follow_up": false}`: what a person gets when
     * their leads are all closed, and when they have none.
     */
    public const string CLOSED_DEFAULTS = 'guild_ai_state_closed_defaults';
    public const string NO_LEAD_DEFAULTS = 'guild_ai_state_no_lead_defaults';

    /**
     * Besides admins, the customer's creator and the owners of their leads.
     */
    private const array EDITOR_ROLES = [
        RolesEnums::MANAGER->value,
        RolesEnums::MANAGER_SINGULAR->value,
        NotifyLeadStakeholdersService::MANAGER_ROLE,
    ];

    public function isEnabled(Apps $app, CompanyInterface $company): bool
    {
        return $app->getBool(self::FLAG) || $company->getBool(self::FLAG);
    }

    public function canEdit(Users $user, People $people): bool
    {
        return $user->isAdmin()
            || $user->isAn(...self::EDITOR_ROLES)
            || (int) $people->users_id === $user->getId()
            || LeadsRepository::getPeopleOwnLeads($people)->where('leads_owner_id', $user->getId())->exists();
    }

    /**
     * Null means the lead's own fields still apply: the setting is off, or the person was never enrolled.
     */
    public function read(People $people): ?PeopleAiState
    {
        return $this->isEnabled($people->app, $people->company) ? $this->stored($people) : null;
    }

    public function stored(People $people): ?PeopleAiState
    {
        $stored = $people->get(PeopleAiState::FIELD);

        return $stored === null ? null : PeopleAiState::fromStored($stored);
    }

    /**
     * Consent is not part of the saved state, so a stop request mutes without rewriting it. A mode
     * nobody picked by hand follows the current lead type's default for this moment of the day
     * (open or closed hours), as on a lead that keeps its own settings; the saved mode answers when
     * the type sets none.
     */
    public function effectiveMode(
        PeopleAiState $state,
        People $people,
        ?Lead $lead = null,
        ?bool $isWithinWorkingHours = null
    ): IntelligenceModeEnum {
        if (ConsentGuard::isDoNotContact($people, $lead)) {
            return IntelligenceModeEnum::IDLE;
        }

        if ($state->aiModeManual || $state->currentLeadId === null) {
            return $state->aiMode;
        }

        $current = $lead?->getId() === $state->currentLeadId
            ? $lead
            : LeadsRepository::getPeopleAiStateLead($people, $state);
        $typeDefault = $current !== null
            ? new LeadConfigurationService()->getLeadTypeAiModeDefault($current, $isWithinWorkingHours)
            : null;

        return $this->mode($typeDefault) ?? $state->aiMode;
    }

    /**
     * What the state should be now. The current lead is kept while it is still open, so a new lead
     * changes nothing; only when it stops being eligible does the newest open lead take over and
     * reset both settings to its defaults.
     */
    public function resolve(People $people, ?PeopleAiState $previous): PeopleAiState
    {
        $lead = $this->selectCurrentLead($people, $previous?->currentLeadId);
        $context = match (true) {
            $lead !== null => PeopleAiContextEnum::OPEN,
            LeadsRepository::getPeopleOwnLeads($people)->exists() => PeopleAiContextEnum::CLOSED,
            default => PeopleAiContextEnum::NO_LEAD,
        };

        if ($previous?->context === $context && $previous->currentLeadId === $lead?->getId()) {
            return $previous;
        }

        [$aiMode, $followUp] = $lead !== null
            ? $this->leadDefaults($lead)
            : $this->companyDefaults($people->company, $context);

        $state = new PeopleAiState(
            context: $context,
            currentLeadId: $lead?->getId(),
            aiMode: $aiMode,
            followUp: $followUp,
            revision: $previous->revision ?? 0,
        );

        return $previous === null ? $this->withLegacyChoices($people, $lead, $state) : $state;
    }

    /**
     * Enrollment only: an open lead other than the current one was pinned by hand to a mode the
     * person would not keep, so a human should pick which choice stands.
     */
    public function hasLegacyConflict(People $people, PeopleAiState $state): bool
    {
        return LeadsRepository::getPeopleOpenLeads($people)
            ->get()
            ->contains(
                fn (Lead $lead): bool => (bool) $lead->get(LeadConfigurationEnum::AI_MODE_IS_MANUAL->value)
                    && $this->mode($lead->get(IntelligenceConfigurationEnum::AI_MODE->value)) !== $state->aiMode
            );
    }

    private function selectCurrentLead(People $people, ?int $currentLeadId): ?Lead
    {
        $current = $currentLeadId !== null
            ? LeadsRepository::getPeopleOpenLeads($people)->find($currentLeadId)
            : null;

        return $current ?? LeadsRepository::getPeopleNewestOpenLead($people);
    }

    /**
     * A lead type and company that set none leave the AI and follow-up running, as an unconfigured
     * lead does.
     *
     * @return array{0: IntelligenceModeEnum, 1: bool}
     */
    private function leadDefaults(Lead $lead): array
    {
        [$aiMode, $followUp] = new LeadConfigurationService()->newLeadDefaults($lead);

        return [
            $this->mode($aiMode) ?? IntelligenceModeEnum::FULL_ON,
            filter_var($followUp ?? true, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /**
     * A company that never set the pair gets Off for both: with no open lead, staying quiet is the
     * safe reading.
     *
     * @return array{0: IntelligenceModeEnum, 1: bool}
     */
    private function companyDefaults(Companies $company, PeopleAiContextEnum $context): array
    {
        $defaults = $company->get(
            $context === PeopleAiContextEnum::CLOSED ? self::CLOSED_DEFAULTS : self::NO_LEAD_DEFAULTS
        );

        return [
            $this->mode($defaults['ai_mode'] ?? null) ?? IntelligenceModeEnum::IDLE,
            filter_var($defaults['ai_follow_up'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /**
     * Enrollment only: what a person pinned by hand before, on the lead that becomes current or on
     * their own record when they have none, stays pinned.
     */
    private function withLegacyChoices(People $people, ?Lead $lead, PeopleAiState $state): PeopleAiState
    {
        $pinned = $lead ?? $people;

        return $state->withManualChanges(
            aiMode: (bool) $pinned->get(LeadConfigurationEnum::AI_MODE_IS_MANUAL->value)
                ? $this->mode($pinned->get(IntelligenceConfigurationEnum::AI_MODE->value))
                : null,
            followUp: $lead !== null && (bool) $lead->get(LeadConfigurationEnum::AI_FOLLOW_UP_IS_MANUAL->value)
                ? $lead->isAiFollowUpEnabled()
                : null,
        );
    }

    private function mode(mixed $value): ?IntelligenceModeEnum
    {
        $mode = IntelligenceModeEnum::tryFrom((string) $value);

        return $mode?->isOff() ? IntelligenceModeEnum::IDLE : $mode;
    }
}
