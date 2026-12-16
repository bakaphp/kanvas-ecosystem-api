<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Actions;

use Illuminate\Support\Facades\Context;
use Kanvas\Guild\Customers\Enums\PeopleLeadChangeEnum;
use Kanvas\Guild\Customers\Events\PeopleUpdateEvent;
use Kanvas\Guild\Customers\Jobs\ReconcilePeopleAiStateJob;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Repositories\PeoplesRepository;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * A lead was created, closed, reopened, removed or moved to another person: each person it touches
 * gets their current lead re-checked and the change kept in their history. A reassignment is two
 * separate people; settings never travel with the lead.
 */
final class RecordPeopleLeadChangeAction
{
    public function __construct(
        private readonly Lead $lead,
        private readonly PeopleLeadChangeEnum $change,
        private readonly ?int $previousPeopleId = null,
    ) {
    }

    public function execute(): void
    {
        $people = PeoplesRepository::getByIds(
            array_filter([$this->lead->people_id, $this->previousPeopleId]),
            $this->lead->company,
            $this->lead->app
        );

        // One at a time: on a reassignment, a person whose state is busy must not cost the other their re-check.
        foreach ($people as $person) {
            rescue(fn () => $this->recordFor($person));
        }
    }

    private function recordFor(People $person): void
    {
        $state = new UpdatePeopleAiStateAction($person, reason: 'lead_' . $this->change->value)->execute();

        rescue(fn () => $person->emitLedgerEvent(
            eventType: 'people.lead.changed',
            payload: [
                'lead_id' => $this->lead->getId(),
                'change' => $this->change->value,
                'leads_status_id' => $this->lead->leads_status_id,
                'people_id' => $this->lead->people_id,
                'previous_people_id' => $this->previousPeopleId,
                'is_current' => $state->currentLeadId === $this->lead->getId(),
            ],
            actorType: 'System',
        ));

        // The lead list on the person's screen changed even when their settings did not.
        PeopleUpdateEvent::dispatch($person);

        // A new lead is the moment to ask the CRM whether the current one is still open; a lead the
        // CRM check itself pulled in must not queue another check.
        $isNewInquiry = $this->change === PeopleLeadChangeEnum::CREATED
            && ! Context::hasHidden(ReconcilePeopleAiStateJob::RECONCILING);

        if ($isNewInquiry) {
            ReconcilePeopleAiStateJob::dispatch($person);
        }
    }
}
