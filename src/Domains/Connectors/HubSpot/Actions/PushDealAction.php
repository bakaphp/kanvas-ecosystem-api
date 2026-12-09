<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Actions;

use Illuminate\Support\Facades\Cache;
use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;
use Kanvas\Connectors\HubSpot\Exceptions\HubSpotApiException;
use Kanvas\Connectors\HubSpot\Exceptions\HubSpotNotSyncableException;
use Kanvas\Connectors\HubSpot\Mapping\DealProperties;
use Kanvas\Connectors\HubSpot\Support\HubSpotClient;
use Kanvas\Connectors\HubSpot\Support\HubSpotLink;
use Kanvas\Connectors\HubSpot\Support\HubSpotPipelines;
use Kanvas\Connectors\HubSpot\Support\HubSpotPushedState;
use Kanvas\Connectors\HubSpot\Support\HubSpotStatuses;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadParticipant;
use Kanvas\Guild\Pipelines\Models\Pipeline;
use Kanvas\Guild\Pipelines\Models\PipelineStage;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;

/**
 * Lead → HubSpot deal.
 *
 * - Sends only the properties that changed since the last sync (HubSpotPushedState).
 * - A lead with no stage starts in the entry stage of the pipeline linked to HubSpot's default one,
 *   on both sides. A lead whose stage isn't in HubSpot (its pipeline was refused) stays in Kanvas.
 * - The lead's person and its participants are associated with the deal, and only ever added: a
 *   contact someone associated in HubSpot is never removed.
 * - A deal HubSpot deleted keeps its link and gets a marker, and is never recreated.
 */
final class PushDealAction
{
    private const int LOCK_SECONDS = 60;

    private const int DEAL_TO_CONTACT = 3;

    private HubSpotClient $client;

    public function __construct(
        private readonly Lead $lead,
        private readonly IntegrationsCompany $integrationCompany,
    ) {
        $this->client = HubSpotClient::for($integrationCompany);
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(): array
    {
        return Cache::lock('hubspot-deal-push:' . $this->lead->getId(), self::LOCK_SECONDS)
            ->block(self::LOCK_SECONDS + 5, fn (): array => $this->push());
    }

    /**
     * @return array<string, mixed>
     */
    private function push(): array
    {
        $lead = Lead::query()->whereKey($this->lead->getId())->first();

        if (! $lead instanceof Lead || ! HubSpotLink::isLive($lead)) {
            return ['skipped' => 'The lead no longer exists.'];
        }

        if (HubSpotLink::isDeleted($lead, CustomFieldEnum::DEAL_ID)) {
            return ['skipped' => 'The deal was deleted in HubSpot.'];
        }

        $properties = DealProperties::fromLead($lead, $this->stageLink($lead));
        $contactIds = $this->contactIds($lead);
        $dealId = $this->client->links()->objectId($lead, CustomFieldEnum::DEAL_ID);

        if ($dealId === null) {
            return $this->create($lead, $properties, $contactIds);
        }

        $pushed = HubSpotPushedState::read($lead, CustomFieldEnum::DEAL_PUSHED);
        $changed = HubSpotPushedState::changed($properties, (array) ($pushed['properties'] ?? []));
        $newContacts = array_values(array_diff($contactIds, (array) ($pushed['contacts'] ?? [])));

        try {
            if ($changed !== []) {
                $this->client->patch('/crm/v3/objects/deals/' . rawurlencode($dealId), ['properties' => $changed]);
            }

            foreach ($newContacts as $contactId) {
                $this->client->put(sprintf(
                    '/crm/v4/objects/deals/%s/associations/default/contacts/%s',
                    rawurlencode($dealId),
                    rawurlencode($contactId)
                ));
            }
        } catch (HubSpotApiException $e) {
            if (! $e->isNotFound()) {
                throw $e;
            }

            HubSpotLink::markDeleted($lead, CustomFieldEnum::DEAL_ID);

            return ['skipped' => 'The deal was deleted in HubSpot.', 'deal_id' => $dealId];
        }

        $this->remember(
            $lead,
            $properties,
            $contactIds,
            (array) ($pushed['contacts'] ?? [])
        );

        return ['updated' => $dealId, 'properties' => array_keys($changed), 'contacts_added' => $newContacts];
    }

    /**
     * @param array<string, string> $properties
     * @param list<string> $contactIds
     * @return array<string, mixed>
     */
    private function create(Lead $lead, array $properties, array $contactIds): array
    {
        $deal = $this->client->post('/crm/v3/objects/deals', [
            'properties' => array_filter($properties, fn (string $value): bool => $value !== ''),
            'associations' => array_map(
                fn (string $contactId): array => HubSpotClient::association($contactId, self::DEAL_TO_CONTACT),
                $contactIds
            ),
        ]);
        $dealId = (string) $deal['id'];

        $this->client->links()->set($lead, CustomFieldEnum::DEAL_ID, $dealId);
        $this->remember($lead, $properties, $contactIds);

        return ['created' => $dealId, 'contacts' => $contactIds];
    }

    /**
     * The HubSpot stage the lead is in, after placing a lead with no stage and moving a lead set to
     * the won or lost status onto its pipeline's closed stage.
     *
     * @return array{hub_id: int, pipeline_id: string, stage_id: string, closed: bool, probability: float}
     */
    private function stageLink(Lead $lead): array
    {
        $stage = $lead->pipeline_stage_id
            ? PipelineStage::query()->whereKey($lead->pipeline_stage_id)->notDeleted()->first()
            : null;

        if (! $stage instanceof PipelineStage) {
            $stage = HubSpotPipelines::entryStage($this->integrationCompany, $this->client->hubId)
                ?? throw new HubSpotNotSyncableException(
                    'No HubSpot pipeline is linked yet; the lead stays in Kanvas.'
                );
            $this->moveTo($lead, $stage);
        }

        $outcome = HubSpotStatuses::closedOutcome(
            $lead->company,
            $lead->leads_status_id ? (int) $lead->leads_status_id : null
        );
        $pipeline = Pipeline::query()->whereKey($stage->pipelines_id)->first();

        if ($outcome !== null && $pipeline instanceof Pipeline) {
            $closed = HubSpotPipelines::closedStage($pipeline, $this->client->hubId, won: $outcome);

            if ($closed instanceof PipelineStage && $closed->getId() !== $stage->getId()) {
                $this->moveTo($lead, $closed);
                $stage = $closed;
            }
        }

        $link = HubSpotPipelines::linkOf($stage, $this->client->hubId);

        if ($link === null) {
            $reason = HubSpotPipelines::unlinked($this->integrationCompany)[(string) $stage->pipelines_id]
                ?? sprintf('stage "%s" is not in HubSpot', $stage->name);

            throw new HubSpotNotSyncableException(sprintf(
                'HubSpot refused pipeline "%s": %s. The lead stays in Kanvas.',
                $pipeline?->name ?? (string) $stage->pipelines_id,
                $reason
            ));
        }

        return $link;
    }

    private function moveTo(Lead $lead, PipelineStage $stage): void
    {
        $lead->pipeline_id = $stage->pipelines_id;
        $lead->pipeline_stage_id = $stage->getId();
        $lead->withoutWorkflows(fn () => $lead->saveOrFail());
    }

    /**
     * @return list<string>
     */
    private function contactIds(Lead $lead): array
    {
        $people = $lead->people_id ? People::query()->whereKey($lead->people_id)->first() : null;
        $participants = People::query()
            ->whereIn('id', LeadParticipant::query()->where('leads_id', $lead->getId())->pluck('peoples_id'))
            ->orderBy('id')
            ->get();

        $ids = [];

        foreach (array_filter([$people, ...$participants->all()]) as $person) {
            $contactId = new PushContactAction($person, $this->client)->execute();

            if ($contactId !== null) {
                $ids[] = $contactId;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param array<string, string> $properties
     * @param list<string> $contactIds
     * @param list<string> $previousContacts
     */
    private function remember(
        Lead $lead,
        array $properties,
        array $contactIds,
        array $previousContacts = []
    ): void {
        HubSpotPushedState::write($lead, CustomFieldEnum::DEAL_PUSHED, [
            'properties' => $properties,
            'contacts' => array_values(array_unique([...$previousContacts, ...$contactIds])),
        ]);
    }
}
