<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Actions;

use Illuminate\Support\Facades\Cache;
use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;
use Kanvas\Connectors\HubSpot\Exceptions\HubSpotApiException;
use Kanvas\Connectors\HubSpot\Mapping\ContactProperties;
use Kanvas\Connectors\HubSpot\Support\HubSpotClient;
use Kanvas\Connectors\HubSpot\Support\HubSpotLink;
use Kanvas\Connectors\HubSpot\Support\HubSpotPushedState;
use Kanvas\Guild\Customers\Models\People;

/**
 * People → HubSpot contact. Returns the contact id, or null when HubSpot deleted the contact: a
 * deleted contact is never recreated by a push.
 */
final class PushContactAction
{
    private const int LOCK_SECONDS = 60;

    public function __construct(
        private readonly People $people,
        private readonly HubSpotClient $client,
    ) {
    }

    public function execute(): ?string
    {
        return Cache::lock('hubspot-contact-push:' . $this->people->getId(), self::LOCK_SECONDS)
            ->block(self::LOCK_SECONDS + 5, fn (): ?string => $this->push());
    }

    private function push(): ?string
    {
        if (HubSpotLink::isDeleted($this->people, CustomFieldEnum::CONTACT_ID)) {
            return null;
        }

        $properties = ContactProperties::fromPeople($this->people);
        $contactId = $this->client->links()->objectId($this->people, CustomFieldEnum::CONTACT_ID);

        if ($contactId === null) {
            $contactId = $this->create($properties);
            $this->client->links()->set($this->people, CustomFieldEnum::CONTACT_ID, $contactId);
            HubSpotPushedState::write($this->people, CustomFieldEnum::CONTACT_PUSHED, $properties);

            return $contactId;
        }

        $changed = HubSpotPushedState::changed(
            $properties,
            HubSpotPushedState::read($this->people, CustomFieldEnum::CONTACT_PUSHED),
            ContactProperties::same(...)
        );

        if ($changed === []) {
            return $contactId;
        }

        try {
            $this->client->patch('/crm/v3/objects/contacts/' . rawurlencode($contactId), ['properties' => $changed]);
        } catch (HubSpotApiException $e) {
            if (! $e->isNotFound()) {
                throw $e;
            }

            HubSpotLink::markDeleted($this->people, CustomFieldEnum::CONTACT_ID);

            return null;
        }

        HubSpotPushedState::write($this->people, CustomFieldEnum::CONTACT_PUSHED, $properties);

        return $contactId;
    }

    /**
     * By email when there is one, so a person HubSpot already has is linked, never duplicated.
     *
     * @param array<string, string> $properties
     */
    private function create(array $properties): string
    {
        $values = array_filter($properties, fn (string $value): bool => $value !== '');

        if (($values['email'] ?? '') === '') {
            return (string) $this->client->post('/crm/v3/objects/contacts', ['properties' => $values])['id'];
        }

        $path = '/crm/v3/objects/contacts/batch/upsert';
        $result = $this->client->post($path, [
            'inputs' => [[
                'idProperty' => 'email',
                'id' => $values['email'],
                'properties' => $values,
            ]],
        ], idempotent: true);
        $contactId = (string) ($result['results'][0]['id'] ?? '');

        // A 207 carries its errors in the body and no result.
        if ($contactId === '') {
            throw new HubSpotApiException(
                207,
                $result,
                'POST',
                $path
            );
        }

        return $contactId;
    }
}
