<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Actions;

use Carbon\Carbon;
use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;
use Kanvas\Connectors\HubSpot\Exceptions\HubSpotApiException;
use Kanvas\Connectors\HubSpot\Mapping\DealProperties;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnection;
use Kanvas\Connectors\HubSpot\Support\HubSpotEvents;
use Kanvas\Connectors\HubSpot\Support\HubSpotLink;
use Kanvas\Connectors\HubSpot\Support\HubSpotOwners;
use Kanvas\Connectors\HubSpot\Support\HubSpotPipelines;
use Kanvas\Connectors\HubSpot\Support\HubSpotPushedState;
use Kanvas\Connectors\HubSpot\Support\HubSpotStatuses;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Actions\AddLeadParticipantAction;
use Kanvas\Guild\Leads\Actions\MergeLeadAction;
use Kanvas\Guild\Leads\DataTransferObject\LeadsParticipant;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadParticipant;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Guild\Pipelines\Models\PipelineStage;

/**
 * HubSpot deal → Lead.
 *
 * - Writes only what the deal owns: name, description, stage (and with it the won / lost / open
 *   status, close date and lost reason) and owner. Source, type, receiver, followers and custom
 *   fields are never touched.
 * - The lead's person is its current one while that contact is still on the deal, else the contact
 *   with the lowest id; every other contact on the deal is a participant.
 * - A deal with no contact waits: a Kanvas lead needs a person.
 * - A deleted deal soft-deletes its lead and keeps the link, so a restore finds it again. A lead
 *   deleted in Kanvas is never brought back by a change in HubSpot.
 * - With `$matchExisting` (the import), an unlinked deal adopts its person's single open unlinked
 *   lead instead of creating one.
 */
final class SyncHubSpotDealAction
{
    /**
     * @param list<array<string, mixed>> $events
     */
    public function __construct(
        private readonly HubSpotConnection $connection,
        private readonly string $dealId,
        private readonly array $events = [],
        private readonly bool $matchExisting = false,
    ) {
    }

    public function execute(): ?Lead
    {
        $lead = $this->repointMerged() ?? $this->linked($this->dealId);

        try {
            $deal = $this->connection->client->get('/crm/v3/objects/deals/' . rawurlencode($this->dealId), [
                'properties' => implode(',', DealProperties::NAMES),
                'associations' => 'contacts',
            ]);
        } catch (HubSpotApiException $e) {
            if (! $e->isNotFound()) {
                throw $e;
            }

            return $this->deleted($lead);
        }

        if ($lead instanceof Lead && ! HubSpotLink::isLive($lead)) {
            if (! HubSpotLink::isDeleted($lead, CustomFieldEnum::DEAL_ID)) {
                return null;
            }

            $this->restore($lead);
        }

        $people = $this->peopleOf($deal);

        if ($people === []) {
            return $lead;
        }

        $person = $this->primary($lead, $people);
        $lead ??= $this->matchExisting ? $this->openLeadOf($person) : null;
        $lead ??= $this->create($person);

        $this->apply($lead, (array) ($deal['properties'] ?? []), $person);
        $this->syncParticipants($lead, $person, $people);

        $this->connection->links()->set($lead, CustomFieldEnum::DEAL_ID, $this->dealId);
        $this->rememberPushed($lead, array_keys($people));

        return $lead;
    }

    private function linked(string $dealId): ?Lead
    {
        return $this->connection->links()->find(Lead::class, CustomFieldEnum::DEAL_ID, $dealId);
    }

    /**
     * A merge leaves one deal: its lead is the one linked to the survivor, else the first linked to a
     * merged-away deal. Two linked leads become one through the lead merge.
     */
    private function repointMerged(): ?Lead
    {
        $merge = HubSpotEvents::first($this->events, 'merge');

        if ($merge === null) {
            return null;
        }

        $target = $this->linked($this->dealId);

        foreach ((array) ($merge['mergedObjectIds'] ?? []) as $mergedId) {
            $lead = $this->linked((string) $mergedId);

            if (! $lead instanceof Lead || ! HubSpotLink::isLive($lead) || $lead->getId() === $target?->getId()) {
                continue;
            }

            if ($target === null) {
                $this->connection->links()->set($lead, CustomFieldEnum::DEAL_ID, $this->dealId);
                $target = $lead;

                continue;
            }

            new MergeLeadAction($lead, $target, $this->connection->user)->execute();
        }

        return $target;
    }

    private function deleted(?Lead $lead): ?Lead
    {
        if ($lead instanceof Lead && HubSpotLink::isLive($lead)) {
            HubSpotLink::markDeleted($lead, CustomFieldEnum::DEAL_ID);
            $lead->withoutWorkflows(fn () => $lead->softDelete());
        }

        return null;
    }

    private function restore(Lead $lead): void
    {
        HubSpotLink::clearDeleted($lead, CustomFieldEnum::DEAL_ID);
        $lead->is_deleted = 0;
        $lead->withoutWorkflows(fn () => $lead->saveOrFail());
    }

    /**
     * @param array<string, mixed> $deal
     * @return array<string, People> contact id => person, in contact id order
     */
    private function peopleOf(array $deal): array
    {
        $people = [];

        foreach ((array) ($deal['associations']['contacts']['results'] ?? []) as $association) {
            $contactId = (string) ($association['id'] ?? '');

            if ($contactId === '' || isset($people[$contactId])) {
                continue;
            }

            $person = new SyncHubSpotContactAction($this->connection, $contactId)->execute();

            if ($person instanceof People) {
                $people[$contactId] = $person;
            }
        }

        uksort($people, fn (string $a, string $b): int => strnatcmp($a, $b));

        return $people;
    }

    /**
     * HubSpot's deal–contact association has no primary: the current person stays while still on the
     * deal, else the lowest contact id, which is stable across reads.
     *
     * @param array<string, People> $people
     */
    private function primary(?Lead $lead, array $people): People
    {
        foreach ($people as $person) {
            if ($lead instanceof Lead && $person->getId() === (int) $lead->people_id) {
                return $person;
            }
        }

        return reset($people);
    }

    private function openLeadOf(People $person): ?Lead
    {
        $candidates = Lead::query()
            ->where('people_id', $person->getId())
            ->fromCompany($this->connection->company->getId())
            ->fromApp($this->connection->app)
            ->notDeleted()
            ->get()
            ->filter(fn (Lead $lead): bool => $lead->isOpen()
                && $this->connection->links()->objectId($lead, CustomFieldEnum::DEAL_ID) === null);

        return $candidates->count() === 1 ? $candidates->first() : null;
    }

    /**
     * Written directly rather than through CreateLeadAction, which re-saves the person from a DTO and
     * would overwrite what the contact sync just wrote. Workflows stay off: a lead that arrives from
     * HubSpot is not announced, and must not be pushed back.
     */
    private function create(People $person): Lead
    {
        $lead = new Lead();
        $lead->apps_id = $this->connection->app->getId();
        $lead->companies_id = $this->connection->company->getId();
        $lead->companies_branches_id = $this->connection->company->defaultBranch->getId();
        $lead->users_id = $this->connection->user->getId();
        $lead->people_id = $person->getId();
        $lead->firstname = (string) $person->firstname;
        $lead->lastname = (string) $person->lastname;
        $lead->email = $person->getEmails()->first()?->value;
        $lead->phone = (string) $person->getPhones()->first()?->value;
        $lead->title = trim($person->firstname . ' ' . $person->lastname);
        $lead->leads_owner_id = 0;
        $lead->leads_receivers_id = 0;
        $lead->leads_types_id = 0;
        $lead->leads_sources_id = 0;
        $lead->leads_status_id = LeadStatus::getDefault($this->connection->app, $this->connection->company)->getId();
        $lead->withoutWorkflows(fn () => $lead->saveOrFail());

        return $lead;
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function apply(Lead $lead, array $properties, People $person): void
    {
        $name = trim((string) ($properties['dealname'] ?? ''));

        if ($name !== '') {
            $lead->title = $name;
        }

        if (isset($properties['description'])) {
            $lead->description = (string) $properties['description'];
        }

        $lead->people_id = $person->getId();

        $ownerId = HubSpotOwners::userForOwner(
            $this->connection->company,
            isset($properties['hubspot_owner_id']) ? (string) $properties['hubspot_owner_id'] : null
        );

        if ($ownerId !== null) {
            $lead->leads_owner_id = $ownerId;
        }

        $closedAt = $this->applyStage(
            $lead,
            (string) ($properties['pipeline'] ?? ''),
            (string) ($properties['dealstage'] ?? ''),
            $properties
        );

        $lead->withoutWorkflows(fn () => $lead->saveOrFail());

        // After the save: a status that turns closed stamps `closed_at` with the time of the change
        // (TracksClosedAt), and HubSpot's own close date is the deal's, so it is written over that stamp.
        if ($closedAt !== null && ! $closedAt->equalTo($lead->closed_at)) {
            $lead->closed_at = $closedAt;
            $lead->withoutWorkflows(fn () => $lead->saveOrFail());
        }
    }

    /**
     * Moves the lead to the deal's stage and status. Returns HubSpot's close date when the stage is
     * closed and the deal has one.
     *
     * @param array<string, mixed> $properties
     */
    private function applyStage(
        Lead $lead,
        string $pipelineId,
        string $stageId,
        array $properties
    ): ?Carbon {
        if ($pipelineId === '' || $stageId === '') {
            return null;
        }

        $stage = $this->stage($pipelineId, $stageId);

        if (! $stage instanceof PipelineStage) {
            return null;
        }

        $link = (array) HubSpotPipelines::linkOf($stage, $this->connection->hubId());
        $lead->pipeline_id = $stage->pipelines_id;
        $lead->pipeline_stage_id = $stage->getId();

        $this->applyStatus($lead, $link);

        if (! $link['closed']) {
            return null;
        }

        if ($link['probability'] <= 0.0 && isset($properties['closed_lost_reason'])) {
            $lead->reason_lost = (string) $properties['closed_lost_reason'];
        }

        $closeDate = (string) ($properties['closedate'] ?? '');

        return $closeDate !== '' ? Carbon::parse($closeDate) : null;
    }

    /**
     * A closed stage sets won or lost. An open stage resets to the open status only a lead the sync
     * marked won or lost (or one with no status): a tenant's own open statuses are theirs.
     *
     * @param array{closed: bool, probability: float} $link
     */
    private function applyStatus(Lead $lead, array $link): void
    {
        $status = HubSpotStatuses::forStage($this->connection->company, $link);
        $currentIsOwned = HubSpotStatuses::closedOutcome(
            $this->connection->company,
            (int) $lead->leads_status_id
        ) !== null;

        if ($status !== null && ($link['closed'] || $currentIsOwned || ! $lead->leads_status_id)) {
            $lead->leads_status_id = $status;
        }
    }

    /**
     * A stage HubSpot added since the pipelines were linked is linked on the spot.
     */
    private function stage(string $pipelineId, string $stageId): ?PipelineStage
    {
        $stage = $this->linkedStage($pipelineId, $stageId);

        if ($stage instanceof PipelineStage) {
            return $stage;
        }

        $this->connection->integrationCompany->refresh();
        new LinkHubSpotPipelinesAction($this->connection)->execute();

        return $this->linkedStage($pipelineId, $stageId);
    }

    private function linkedStage(string $pipelineId, string $stageId): ?PipelineStage
    {
        return HubSpotPipelines::stageFor(
            $this->connection->company,
            $this->connection->hubId(),
            $pipelineId,
            $stageId
        );
    }

    /**
     * Every contact on the deal besides the person is a participant. A participant whose contact
     * left the deal in HubSpot leaves the lead; participants added in Kanvas that HubSpot never had
     * are left alone.
     *
     * @param array<string, People> $people
     */
    private function syncParticipants(Lead $lead, People $person, array $people): void
    {
        $onDeal = array_map(fn (People $participant): int => $participant->getId(), $people);

        foreach ($people as $participant) {
            if ($participant->getId() === $person->getId()) {
                continue;
            }

            $addParticipant = new AddLeadParticipantAction(new LeadsParticipant(
                app: $this->connection->app,
                company: $this->connection->company,
                user: $this->connection->user,
                lead: $lead,
                people: $participant,
            ));
            $addParticipant->runWorkflow = false;
            $addParticipant->execute();
        }

        $leftTheDeal = People::query()
            ->whereIn(
                'id',
                LeadParticipant::query()
                    ->where('leads_id', $lead->getId())
                    ->whereNotIn('peoples_id', $onDeal)
                    ->pluck('peoples_id')
            )
            ->get()
            ->filter(fn (People $people): bool => $this->connection->links()
                ->objectId($people, CustomFieldEnum::CONTACT_ID) !== null)
            ->map(fn (People $people): int => $people->getId());

        LeadParticipant::query()
            ->where('leads_id', $lead->getId())
            ->whereIn('peoples_id', [$person->getId(), ...$leftTheDeal->all()])
            ->delete();
    }

    /**
     * What HubSpot now holds, as Kanvas would push it: the next push of this lead sends nothing
     * unless the lead changes.
     *
     * @param list<string> $contactIds
     */
    private function rememberPushed(Lead $lead, array $contactIds): void
    {
        $stage = $lead->pipeline_stage_id
            ? PipelineStage::query()->whereKey($lead->pipeline_stage_id)->first()
            : null;
        $link = $stage instanceof PipelineStage
            ? HubSpotPipelines::linkOf($stage, $this->connection->hubId())
            : null;

        if ($link === null) {
            return;
        }

        HubSpotPushedState::write($lead, CustomFieldEnum::DEAL_PUSHED, [
            'properties' => DealProperties::fromLead($lead->refresh(), $link),
            'contacts' => array_values(array_map('strval', $contactIds)),
        ]);
    }
}
