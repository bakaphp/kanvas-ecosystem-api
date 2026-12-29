<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Actions;

use Illuminate\Support\Facades\Cache;
use Kanvas\Guild\Customers\DataTransferObject\PeopleAiState;
use Kanvas\Guild\Customers\Events\PeopleUpdateEvent;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleAiStateService;
use Kanvas\Guild\Customers\Services\PeopleChannelService;
use Kanvas\Guild\Leads\Actions\RecordLeadNoteAction;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Social\Channels\Models\Channel;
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

        rescue(fn () => $this->recordNotes($previous, $state));

        PeopleUpdateEvent::dispatch($this->people);
    }

    /**
     * The current lead's own notes, so its screens show them and its message rules (a CRM note push)
     * run; with no current lead the person's, and no rule runs. Both are also filed in the person's
     * conversation, the feed a screen opened on the person reads.
     */
    private function recordNotes(?PeopleAiState $previous, PeopleAiState $state): void
    {
        $lead = LeadsRepository::getPeopleAiStateLead($this->people, $state);
        $notes = $lead !== null ? new RecordLeadNoteAction($lead) : new RecordPeopleNoteAction($this->people);
        $runWorkflow = $lead !== null;
        $recorded = [];

        // As on a lead, a mode nobody picked (a new current lead's default) is not noted.
        if ($this->aiMode !== null && $state->aiMode !== $previous?->aiMode) {
            $recorded[] = $notes->recordAiModeSet($state->aiMode->value, $this->actor, $runWorkflow);
        }

        // A first write also enrolls the person: the follow-up that applied is noted only when it was picked.
        if (($previous !== null || $this->followUp !== null) && $state->followUp !== $previous?->followUp) {
            $recorded[] = $notes->recordAiFollowUp($state->followUp, $this->actor, $runWorkflow);
        }

        foreach (array_filter($recorded) as $note) {
            new PeopleChannelService()->placeOnPersonChannel(
                $note,
                $this->people,
                Channel::attachedAfterTheOriginal()
            );
        }
    }
}
