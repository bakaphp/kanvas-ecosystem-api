<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Actions;

use Kanvas\Connectors\HubSpot\Client;
use Kanvas\Connectors\HubSpot\Contracts\HubSpotApiInterface;
use Kanvas\Connectors\HubSpot\DataTransferObject\HubSpotContact;
use Kanvas\Connectors\HubSpot\Enums\ConfigurationEnum;
use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Leads\Models\Lead;

final class PushLeadAction
{
    public function __construct(
        private readonly Lead $lead,
        private readonly ?HubSpotApiInterface $client = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function execute(): array
    {
        $client = $this->client ?? new Client(
            (string) $this->lead->company->get(ConfigurationEnum::ACCESS_TOKEN->value),
        );
        $contactId = (string) $this->lead->get(CustomFieldEnum::CONTACT_ID->value);

        if ((bool) $this->lead->is_deleted) {
            if ($contactId !== '') {
                $client->request('delete', '/crm/v3/objects/contacts/' . rawurlencode($contactId));
            }

            return ['deleted' => $contactId !== '', 'id' => $contactId];
        }

        if ($contactId === '') {
            $contact = $client->request('post', '/crm/v3/objects/contacts', HubSpotContact::fromLead($this->lead));
            $contactId = (string) ($contact['id'] ?? '');

            if ($contactId === '') {
                throw new ValidationException('HubSpot did not return an id for the created contact');
            }

            $this->lead->set(CustomFieldEnum::CONTACT_ID->value, $contactId);

            return ['created' => true, 'id' => $contactId];
        }

        $client->request(
            'patch',
            '/crm/v3/objects/contacts/' . rawurlencode($contactId),
            HubSpotContact::fromLead($this->lead),
        );

        return ['updated' => true, 'id' => $contactId];
    }
}
