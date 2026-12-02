<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Actions;

use Kanvas\Connectors\HubSpot\Client;
use Kanvas\Connectors\HubSpot\Contracts\HubSpotApiInterface;
use Kanvas\Connectors\HubSpot\Enums\ConfigurationEnum;
use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Messages\Models\Message;

final class PushLeadNoteAction
{
    public function __construct(
        private readonly Message $message,
        private readonly Lead $lead,
        private readonly ?HubSpotApiInterface $client = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function execute(): array
    {
        if (str_starts_with((string) $this->message->slug, CustomFieldEnum::NOTE_SLUG_PREFIX)) {
            return ['message' => 'Inbound HubSpot note; echo skipped'];
        }

        $contactId = (string) $this->lead->get(CustomFieldEnum::CONTACT_ID->value);
        if ($contactId === '') {
            return ['message' => 'Lead has no HubSpot contact'];
        }

        $client = $this->client ?? new Client(
            (string) $this->lead->company->get(ConfigurationEnum::ACCESS_TOKEN->value),
        );
        $note = $client->request('post', '/crm/v3/objects/notes', [
            'properties' => [
                'hs_note_body' => $this->message->contentText(),
                'hs_timestamp' => $this->message->created_at?->getTimestamp() * 1000,
            ],
        ]);
        $noteId = (string) ($note['id'] ?? '');

        if ($noteId === '') {
            throw new ValidationException('HubSpot did not return an id for the created note');
        }

        $this->message->slug = CustomFieldEnum::NOTE_SLUG_PREFIX . $noteId;
        $this->message->saveQuietly();

        $client->request(
            'put',
            '/crm/v4/objects/notes/' . rawurlencode($noteId)
                . '/associations/contacts/' . rawurlencode($contactId) . '/202',
        );

        return ['created' => true, 'id' => $noteId];
    }
}
