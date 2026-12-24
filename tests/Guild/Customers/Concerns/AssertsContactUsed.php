<?php

declare(strict_types=1);

namespace Tests\Guild\Customers\Concerns;

use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;

trait AssertsContactUsed
{
    protected function assertContactUsed(Lead|People $entity, string $address, string $message = ''): void
    {
        $person = $entity instanceof Lead ? $entity->people : $entity;
        $contact = $person->contacts()->orderBy('id')->get()->first(
            fn (Contact $contact): bool => Contact::normalizeValue($contact->value, $contact->contacts_types_id)
                === Contact::normalizeValue($address, $contact->contacts_types_id)
        );

        $this->assertNotNull($contact, 'the person has a contact at ' . $address);
        $this->assertSame($contact->getId(), $entity->get(ConfigurationEnum::LAST_CONTACT_USED->value), $message);
    }
}
