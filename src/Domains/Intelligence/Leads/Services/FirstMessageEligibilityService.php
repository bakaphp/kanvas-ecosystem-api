<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Leads\Services;

use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\CustomFields\Models\AppsCustomFields;
use Kanvas\Guild\Customers\Services\ConsentGuard;
use Kanvas\Guild\Customers\Services\ConsentKeywordService;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Actions\Outreach\ResolveLeadChannelPreferencesAction;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Leads\DataTransferObject\FirstMessageSetup;
use Kanvas\Intelligence\Leads\Enums\AgentReachOutConfigEnum;
use Kanvas\Intelligence\Leads\Enums\UnsentFirstMessageReasonEnum;
use Kanvas\Intelligence\Services\LeadConfigurationService;

/**
 * What keeps a lead from getting a first message a person asks for by hand. AgentReachOutAction
 * checks part of this itself; a salesperson having written first is only checked here.
 */
final class FirstMessageEligibilityService
{
    /** An agent turn takes minutes; past this the worker that claimed the lead is gone. */
    private const int STUCK_AFTER_MINUTES = 60;

    public readonly FirstMessageSetupService $setups;

    public function __construct(Apps $app)
    {
        $this->setups = new FirstMessageSetupService($app);
    }

    /**
     * Null when the message can go out now.
     */
    public function blocker(Lead $lead): ?UnsentFirstMessageReasonEnum
    {
        $status = $lead->get(AgentReachOutConfigEnum::STATUS->value);
        $wasSent = self::wasSent(
            $status,
            $lead->get(LeadConfigurationEnum::SENT_FIRST_MESSAGE_AT->value),
            $lead->get(LeadConfigurationEnum::FIRST_ANSWER->value)
        );

        if ($wasSent) {
            return UnsentFirstMessageReasonEnum::ALREADY_SENT;
        }
        if ($status === AgentReachOutConfigEnum::STATUS_SCHEDULED) {
            return UnsentFirstMessageReasonEnum::HELD;
        }
        if ($status === AgentReachOutConfigEnum::STATUS_IN_PROGRESS
            && ! self::isStuck($lead->getCustomField(AgentReachOutConfigEnum::STATUS->value))
        ) {
            return UnsentFirstMessageReasonEnum::IN_PROGRESS;
        }

        $setup = $this->setups->forLead($lead);

        return $setup instanceof UnsentFirstMessageReasonEnum ? $setup : $this->leadBlocker($lead, $setup);
    }

    /**
     * The checks on the lead alone, whatever happened to its first message.
     *
     * @param bool|null $aiMuted whether the AI was off at the moment asked about; null reads it now
     */
    public function leadBlocker(
        Lead $lead,
        ?FirstMessageSetup $setup = null,
        ?bool $aiMuted = null
    ): ?UnsentFirstMessageReasonEnum {
        return match (true) {
            ! $lead->isOpen() => UnsentFirstMessageReasonEnum::NOT_ACTIVE,
            $lead->people === null => UnsentFirstMessageReasonEnum::NO_CUSTOMER,
            (bool) $lead->get(LeadConfigurationEnum::OPENED_FROM_CONVERSATION->value)
                => UnsentFirstMessageReasonEnum::CONVERSATION_ALREADY_OPEN,
            ConsentGuard::isDoNotContact($lead->people, $lead),
            ConsentKeywordService::matchesNoContactPhrase((string) $lead->description)
                => UnsentFirstMessageReasonEnum::DO_NOT_CONTACT,
            new ResolveLeadChannelPreferencesAction($lead)->execute() === []
                => UnsentFirstMessageReasonEnum::NO_CONTACT_INFO,
            ! new LeadConfigurationService()->isFirstMessageEnabled($lead)
                => UnsentFirstMessageReasonEnum::FIRST_MESSAGE_OFF,
            $aiMuted ?? $lead->isAiMuted() => UnsentFirstMessageReasonEnum::AI_OFF,
            ! $lead->company->getBool(ConfigurationEnum::AI_ENABLE->value, true)
                => UnsentFirstMessageReasonEnum::COMPANY_AI_OFF,
            $setup !== null && ! $setup->allowsSourceOf($lead) => UnsentFirstMessageReasonEnum::SOURCE_NOT_ALLOWED,
            self::isPersonsAnswer($lead->get(LeadConfigurationEnum::FIRST_ANSWER->value))
                => UnsentFirstMessageReasonEnum::SALESPERSON_ANSWERED,
            $lead->hasBeenContacted(),
            $lead->isConnectedOnCrm(),
            $lead->isConnectedOnEngage() => UnsentFirstMessageReasonEnum::ALREADY_CONTACTED,
            default => null,
        };
    }

    /**
     * Takes the saved values, not the lead: the report reads them for hundreds of leads in one query.
     */
    public static function wasSent(mixed $status, mixed $sentAt, mixed $firstAnswer): bool
    {
        return $status === AgentReachOutConfigEnum::STATUS_SENT
            || ! empty($sentAt)
            // The AI whose agent is not known leaves neither id.
            || (! empty($firstAnswer) && ! self::isPersonsAnswer($firstAnswer));
    }

    public static function isPersonsAnswer(mixed $firstAnswer): bool
    {
        return ! empty(((array) $firstAnswer)['user_id']);
    }

    /**
     * @param AppsCustomFields|null $claim the saved `in_progress` status
     */
    public static function isStuck(?AppsCustomFields $claim): bool
    {
        $claimedAt = $claim?->updated_at ?? $claim?->created_at;

        return $claimedAt !== null
            && Carbon::parse($claimedAt)->lt(now()->subMinutes(self::STUCK_AFTER_MINUTES));
    }
}
