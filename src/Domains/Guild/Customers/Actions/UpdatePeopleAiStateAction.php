<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Actions;

use Illuminate\Support\Facades\Cache;
use Kanvas\Guild\Customers\DataTransferObject\PeopleAiState;
use Kanvas\Guild\Customers\Events\PeopleUpdateEvent;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleAiStateService;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Users\Models\Users;

/**
 * The only writer of a person's AI state. Every run first re-checks which lead is current (enrolling
 * the person if they have no state yet), then applies the settings picked by hand, if any. Run with
 * no settings it is a pure re-check, safe to repeat: it writes only when something changed.
 */
final class UpdatePeopleAiStateAction
{
    private const int LOCK_SECONDS = 30;
    private const int LOCK_WAIT_SECONDS = 10;
    private const string SYSTEM_PREFIX = 'System · ';

    /**
     * @param string|null $reason what moved the state when nobody picked a setting (a lead change, a CRM check)
     * @param Lead|null $followUpLead the lead the follow-up switch was flipped on: the switch is
     *                                dropped unless that lead is the current one when the write runs
     */
    public function __construct(
        private readonly People $people,
        private readonly ?IntelligenceModeEnum $aiMode = null,
        private readonly ?bool $followUp = null,
        private readonly ?Users $actor = null,
        private readonly ?string $reason = null,
        private readonly ?Lead $followUpLead = null,
    ) {
    }

    public function execute(): PeopleAiState
    {
        $service = new PeopleAiStateService();

        // A lock timeout throws, so a writer that could not get its turn never writes.
        [$previous, $state] = Cache::lock($this->lockKey(), self::LOCK_SECONDS)->block(
            self::LOCK_WAIT_SECONDS,
            function () use ($service): array {
                $previous = $service->stored($this->people);
                $state = $service->resolve($this->people, $previous);
                $isFollowUpLeadCurrent = $this->followUpLead === null
                    || $this->followUpLead->getId() === $state->currentLeadId;
                $state = $state->withManualChanges($this->aiMode, $isFollowUpLeadCurrent ? $this->followUp : null);

                if ($previous !== null && $state->equals($previous)) {
                    return [$previous, $previous];
                }

                $state = $state->revised();
                $this->people->set(PeopleAiState::FIELD, $state->toArray());

                return [$previous, $state];
            }
        );

        if ($state !== $previous) {
            $this->publish($previous, $state);
        }

        return $state;
    }

    private function lockKey(): string
    {
        return implode(':', [
            'people-ai-state',
            $this->people->apps_id,
            $this->people->companies_id,
            $this->people->getId(),
        ]);
    }

    /**
     * History is best-effort: the state is already saved and stays usable when the ledger or the
     * note fails. Enrollment writes no note and refreshes no screen, since nothing changed for the rep.
     */
    private function publish(?PeopleAiState $previous, PeopleAiState $state): void
    {
        $isManual = $this->aiMode !== null || $this->followUp !== null;

        rescue(fn () => $this->people->emitLedgerEvent(
            eventType: 'people.ai.state.changed',
            payload: [
                'reason' => match (true) {
                    $isManual => 'manual',
                    $previous === null => 'enrolled',
                    default => $this->reason ?? 'current_lead_changed',
                },
                'revision' => $state->revision,
                'before' => $previous?->toArray(),
                'after' => $state->toArray(),
            ],
            actorType: $this->actor !== null ? 'User' : 'System',
            actorId: $this->actor?->getId(),
        ));

        if ($previous === null && ! $isManual) {
            return;
        }

        // The note's user falls back to the company's agent account, so a change nobody made by
        // hand says so in its text for the screen to label.
        new RecordPeopleNoteAction($this->people)->execute(
            body: ($this->actor === null ? self::SYSTEM_PREFIX : '') . $state->describeChangeFrom($previous),
            tag: LeadMessageTypeEnum::AI_CONTROL->value,
            actingUser: $this->actor,
            fromIa: false,
            isPublic: false,
            messageTypeVerb: LeadMessageTypeEnum::AI_CONTROL->value,
            runWorkflow: false,
        );

        PeopleUpdateEvent::dispatch($this->people);
    }
}
