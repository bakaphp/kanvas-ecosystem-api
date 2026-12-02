<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Actions;

use Kanvas\Connectors\HubSpot\Client;
use Kanvas\Connectors\HubSpot\Contracts\HubSpotApiInterface;
use Kanvas\Connectors\HubSpot\Enums\ConfigurationEnum;
use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\DataTransferObject\Address;
use Kanvas\Guild\Customers\DataTransferObject\Contact;
use Kanvas\Guild\Customers\DataTransferObject\People as PeopleData;
use Kanvas\Guild\Leads\Actions\RecordLeadNoteAction;
use Kanvas\Guild\Leads\Actions\SyncLeadByThirdPartyCustomFieldAction;
use Kanvas\Guild\Leads\DataTransferObject\Lead as LeadData;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Guild\Pipelines\Models\Pipeline;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Spatie\LaravelData\DataCollection;

final class SyncHubSpotEventAction
{
    public function __construct(
        private readonly ReceiverWebhook $receiver,
        private readonly array $event,
        private readonly ?HubSpotApiInterface $client = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function execute(): array
    {
        $subscription = strtolower((string) ($this->event['subscriptionType'] ?? ''));
        $objectId = trim((string) ($this->event['objectId'] ?? ''));
        if ($objectId === '') {
            return ['message' => 'HubSpot event has no object id'];
        }

        if ($subscription === 'contact.deletion') {
            return $this->deleteLead($objectId);
        }

        if (in_array($subscription, ['contact.creation', 'contact.propertychange'], true)) {
            return $this->syncContact($objectId);
        }

        if ($subscription === 'note.creation') {
            return $this->syncNote($objectId);
        }

        return ['message' => 'HubSpot event ignored', 'type' => $subscription];
    }

    /** @return array<string, mixed> */
    private function syncContact(string $contactId): array
    {
        $this->assertNoForeignLead($contactId);
        $contact = $this->api()->request(
            'get',
            '/crm/v3/objects/contacts/' . rawurlencode($contactId),
            ['properties' => 'firstname,lastname,email,phone,company,description'],
        );
        $properties = (array) ($contact['properties'] ?? []);
        $branch = $this->receiver->company->defaultBranch;
        $pipelineStage = Pipeline::query()
            ->fromApp($this->receiver->app)
            ->fromCompany($this->receiver->company)
            ->where('is_default', 1)
            ->first()
            ?->stages()
            ->first();

        $status = LeadStatus::query()
            ->fromApp($this->receiver->app)
            ->fromCompany($this->receiver->company)
            ->notDeleted()
            ->firstOrCreate(
                ['name' => 'new'],
                [
                    'apps_id' => $this->receiver->app->getId(),
                    'companies_id' => $this->receiver->company->getId(),
                    'is_default' => 0,
                ],
            );

        $firstName = trim((string) ($properties['firstname'] ?? ''));
        $lastName = trim((string) ($properties['lastname'] ?? ''));
        $contacts = array_values(array_filter([
            ! empty($properties['email']) ? ['value' => $properties['email'], 'contacts_types_id' => 1] : null,
            ! empty($properties['phone']) ? ['value' => $properties['phone'], 'contacts_types_id' => 2] : null,
        ]));

        $leadData = new LeadData(
            app: $this->receiver->app,
            branch: $branch,
            user: $this->receiver->user,
            title: trim($firstName . ' ' . $lastName) ?: (string) ($properties['email'] ?? 'HubSpot contact'),
            pipeline_stage_id: (int) ($pipelineStage?->getId() ?? 0),
            people: PeopleData::from([
                'app' => $this->receiver->app,
                'branch' => $branch,
                'user' => $this->receiver->user,
                'firstname' => $firstName !== '' ? $firstName : ($lastName !== '' ? $lastName : 'HubSpot'),
                'lastname' => $lastName,
                'contacts' => Contact::collect($contacts, DataCollection::class),
                'address' => Address::collect([], DataCollection::class),
                'custom_fields' => [CustomFieldEnum::CONTACT_ID->value => $contactId],
                'runWorkflow' => false,
            ]),
            status_id: $status->getId(),
            description: isset($properties['description']) ? (string) $properties['description'] : null,
            custom_fields: [CustomFieldEnum::CONTACT_ID->value => $contactId],
            runWorkflow: false,
        );

        $lead = new SyncLeadByThirdPartyCustomFieldAction($leadData)->execute();

        return ['message' => 'HubSpot contact synced', 'lead_id' => $lead->getId()];
    }

    /** @return array<string, mixed> */
    private function deleteLead(string $contactId): array
    {
        $lead = $this->findLead($contactId);

        if ($lead === null) {
            return ['message' => 'HubSpot contact is not linked in Kanvas'];
        }

        $lead->disableWorkflows();
        $lead->softDelete();

        return ['message' => 'Kanvas lead deleted', 'lead_id' => $lead->getId()];
    }

    /** @return array<string, mixed> */
    private function syncNote(string $noteId): array
    {
        $note = $this->api()->request(
            'get',
            '/crm/v3/objects/notes/' . rawurlencode($noteId),
            ['properties' => 'hs_note_body,hs_timestamp'],
        );
        $association = $this->api()->request(
            'get',
            '/crm/v4/objects/notes/' . rawurlencode($noteId) . '/associations/contacts',
        );
        $contactId = (string) ($association['results'][0]['id'] ?? '');
        if ($contactId === '') {
            return ['message' => 'HubSpot note has no associated contact'];
        }

        $lead = $this->findLead($contactId);
        if ($lead === null) {
            return ['message' => 'HubSpot note contact is not linked in Kanvas'];
        }

        $slug = CustomFieldEnum::NOTE_SLUG_PREFIX . $noteId;
        if (Message::query()
            ->fromApp($this->receiver->app)
            ->fromCompany($this->receiver->company)
            ->where('slug', $slug)
            ->exists()) {
            return ['message' => 'HubSpot note already synced'];
        }

        new RecordLeadNoteAction($lead)->execute(
            body: (string) ($note['properties']['hs_note_body'] ?? ''),
            tag: 'hubspot',
            fromIa: false,
            slug: $slug,
        );

        return ['message' => 'HubSpot note synced', 'lead_id' => $lead->getId()];
    }

    private function api(): HubSpotApiInterface
    {
        return $this->client ?? new Client(
            (string) $this->receiver->company->get(ConfigurationEnum::ACCESS_TOKEN->value),
        );
    }

    private function findLead(string $contactId): ?Lead
    {
        $this->assertNoForeignLead($contactId);

        /** @var Lead|null $lead */
        $lead = Lead::getByCustomFieldBuilder(CustomFieldEnum::CONTACT_ID->value, $contactId)
            ->fromApp($this->receiver->app)
            ->fromCompany($this->receiver->company)
            ->first();

        return $lead;
    }

    private function assertNoForeignLead(string $contactId): void
    {
        $existsInAnotherApp = Lead::getByCustomFieldBuilder(CustomFieldEnum::CONTACT_ID->value, $contactId)
            ->fromCompany($this->receiver->company)
            ->where('leads.apps_id', '!=', $this->receiver->app->getId())
            ->exists();

        if ($existsInAnotherApp) {
            throw new ValidationException('HubSpot contact id is already linked in another app');
        }
    }
}
