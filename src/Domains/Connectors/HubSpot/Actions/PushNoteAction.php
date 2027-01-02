<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Actions;

use Illuminate\Support\Facades\Cache;
use Kanvas\Communication\Channels\Email\EmailComposer;
use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;
use Kanvas\Connectors\HubSpot\Enums\ObjectTypeEnum;
use Kanvas\Connectors\HubSpot\Mapping\DealProperties;
use Kanvas\Connectors\HubSpot\Support\HubSpotClient;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;

/**
 * A lead note → a HubSpot note on the lead's deal and its person's contact. The associations go in the
 * create call itself, so a failure can't leave a note on nothing. A lead not yet in HubSpot is pushed
 * first.
 */
final class PushNoteAction
{
    private const int NOTE_TO_CONTACT = 202;

    private const int NOTE_TO_DEAL = 214;

    private const int MAX_BODY = 65_536;

    private const int LOCK_SECONDS = 60;

    private HubSpotClient $client;

    public function __construct(
        private readonly Message $message,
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
        return Cache::lock('hubspot-note-push:' . $this->message->getId(), self::LOCK_SECONDS)
            ->block(self::LOCK_SECONDS + 5, fn (): array => $this->push());
    }

    /**
     * @return array<string, mixed>
     */
    private function push(): array
    {
        if ($this->client->links()->objectId($this->message, CustomFieldEnum::ENGAGEMENT_ID) !== null) {
            return ['skipped' => 'Already in HubSpot.'];
        }

        $body = mb_substr(EmailComposer::withoutSignatureToken($this->message->contentText()), 0, self::MAX_BODY);

        if ($body === '') {
            return ['skipped' => 'Message has no text to note.'];
        }

        if ($this->dealId() === null) {
            new PushDealAction($this->lead, $this->integrationCompany)->execute();
        }

        $associations = array_filter([
            self::NOTE_TO_DEAL => $this->dealId(),
            self::NOTE_TO_CONTACT => $this->contactId(),
        ]);

        $note = $this->client->post('/crm/v3/objects/notes', [
            'properties' => [
                'hs_note_body' => $body,
                'hs_timestamp' => DealProperties::dateTime($this->message->created_at ?? now()),
            ],
            'associations' => array_map(
                fn (int $typeId, string $objectId): array => HubSpotClient::association($objectId, $typeId),
                array_keys($associations),
                array_values($associations)
            ),
        ]);
        $noteId = (string) $note['id'];

        $this->client->links()->set(
            $this->message,
            CustomFieldEnum::ENGAGEMENT_ID,
            SyncHubSpotActivityAction::linkIdFor(ObjectTypeEnum::NOTE, $noteId)
        );

        return ['created' => $noteId];
    }

    private function dealId(): ?string
    {
        $lead = Lead::query()->whereKey($this->lead->getId())->first() ?? $this->lead;

        return $this->client->links()->objectId($lead, CustomFieldEnum::DEAL_ID);
    }

    private function contactId(): ?string
    {
        $person = $this->lead->people_id ? People::query()->whereKey($this->lead->people_id)->first() : null;

        return $person instanceof People
            ? $this->client->links()->objectId($person, CustomFieldEnum::CONTACT_ID)
            : null;
    }
}
