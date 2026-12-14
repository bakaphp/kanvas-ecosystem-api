<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Actions;

use Baka\Support\Str;
use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;
use Kanvas\Connectors\HubSpot\Enums\ObjectTypeEnum;
use Kanvas\Connectors\HubSpot\Exceptions\HubSpotApiException;
use Kanvas\Connectors\HubSpot\Mapping\ContactProperties;
use Kanvas\Connectors\HubSpot\Support\HubSpotAssociations;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnection;
use Kanvas\Connectors\HubSpot\Support\HubSpotEvents;
use Kanvas\Connectors\HubSpot\Support\HubSpotLink;
use Kanvas\Connectors\HubSpot\Support\HubSpotPushedState;
use Kanvas\Guild\Customers\Actions\Communication\ApplyDoNotContactAction;
use Kanvas\Guild\Customers\Actions\CreatePeopleAction;
use Kanvas\Guild\Customers\DataTransferObject\Address;
use Kanvas\Guild\Customers\DataTransferObject\Contact;
use Kanvas\Guild\Customers\DataTransferObject\People as PeopleData;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\Address as AddressModel;
use Kanvas\Guild\Customers\Models\Contact as ContactModel;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Repositories\PeoplesRepository;
use Kanvas\Guild\Organizations\Models\Organization;
use Spatie\LaravelData\DataCollection;

/**
 * HubSpot contact → People.
 *
 * - An unlinked contact is matched to the company's People by email before one is created.
 * - What HubSpot changed since the last sync (against what it held then, HubSpotPushedState) is
 *   written to the person's slots (ContactProperties): a new value replaces the slot's, a cleared one
 *   removes it. A first name is never cleared, since a person needs one. The person's other contacts
 *   and addresses are Kanvas's and are never touched.
 * - On the first link HubSpot's values take the slots and whatever they displace is kept as an extra
 *   contact or a non-default address, so linking loses nothing on either side.
 * - A contact deleted in HubSpot keeps its person (leads need their person); the link gets a marker.
 * - A GDPR erase in HubSpot opts the person out everywhere, erases their name, contacts and addresses,
 *   and marks them so they are never sent to HubSpot again.
 */
final class SyncHubSpotContactAction
{
    /**
     * @param list<array<string, mixed>> $events
     */
    public function __construct(
        private readonly HubSpotConnection $connection,
        private readonly string $contactId,
        private readonly array $events = [],
    ) {
    }

    public function execute(): ?People
    {
        $people = $this->linked($this->contactId);

        if (HubSpotEvents::has($this->events, 'privacydeletion')) {
            if ($people instanceof People) {
                $this->erase($people);
            }

            return null;
        }

        $people = $this->connection->links()->repointMerged(
            People::class,
            CustomFieldEnum::CONTACT_ID,
            $this->events,
            $this->contactId
        );

        try {
            $contact = $this->connection->client->get('/crm/v3/objects/contacts/' . rawurlencode($this->contactId), [
                'properties' => implode(',', ContactProperties::NAMES),
            ]);
        } catch (HubSpotApiException $e) {
            if (! $e->isNotFound()) {
                throw $e;
            }

            if ($people instanceof People) {
                HubSpotLink::markDeleted($people, CustomFieldEnum::CONTACT_ID);
            }

            return null;
        }

        if ($people instanceof People && ! HubSpotLink::isLive($people)) {
            return null;
        }

        $properties = $this->properties($contact);

        if ($people instanceof People) {
            HubSpotLink::clearDeleted($people, CustomFieldEnum::CONTACT_ID);
            $previous = HubSpotPushedState::read($people, CustomFieldEnum::CONTACT_PUSHED);
            $this->apply($people, $properties, $previous);
        } else {
            $people = $this->byEmail($properties['email']) ?? $this->create($properties);
            $this->apply($people, $properties, []);
        }

        $this->connection->links()->set($people, CustomFieldEnum::CONTACT_ID, $this->contactId);
        HubSpotPushedState::write($people, CustomFieldEnum::CONTACT_PUSHED, $properties);
        $this->joinOrganizations($people);

        return $people;
    }

    /**
     * The person joins the organization of each company the contact is on, syncing a company that has
     * none yet. Only ever added: leaving a company in HubSpot doesn't take the person out.
     */
    private function joinOrganizations(People $people): void
    {
        if (! $this->connection->readsCompanies()) {
            return;
        }

        try {
            $companyIds = HubSpotAssociations::ids(
                $this->connection->client,
                ObjectTypeEnum::CONTACT,
                $this->contactId,
                ObjectTypeEnum::COMPANY
            );

            foreach ($companyIds as $companyId) {
                $organization = $this->connection->links()
                    ->find(Organization::class, CustomFieldEnum::COMPANY_ID, $companyId);

                $mergedAway = $organization?->merged_into_organization_id !== null
                    && ! HubSpotLink::isLive($organization);

                if ($organization === null || $mergedAway) {
                    $organization = new SyncHubSpotCompanyAction($this->connection, $companyId)->execute();
                }

                if (HubSpotLink::isLive($organization)) {
                    $organization->addPeople($people);
                }
            }
        } catch (HubSpotApiException $e) {
            if ($e->status !== 403) {
                throw $e;
            }
        }
    }

    private function linked(string $contactId): ?People
    {
        return $this->connection->links()->find(People::class, CustomFieldEnum::CONTACT_ID, $contactId);
    }

    /**
     * @param array<string, mixed> $contact
     * @return array<string, string>
     */
    private function properties(array $contact): array
    {
        $properties = (array) ($contact['properties'] ?? []);
        $values = [];

        foreach (ContactProperties::NAMES as $name) {
            $values[$name] = trim((string) ($properties[$name] ?? ''));
        }

        $values['email'] = strtolower($values['email']);

        return $values;
    }

    /**
     * @param array<string, string> $properties what HubSpot holds now
     * @param array<string, mixed> $previous what it held at the last sync; empty on the first link
     */
    private function apply(People $people, array $properties, array $previous): void
    {
        $firstLink = $previous === [];
        $changed = fn (string $name): bool => $firstLink
            ? $properties[$name] !== ''
            : ! ContactProperties::same($name, (string) ($previous[$name] ?? ''), $properties[$name]);

        if ($changed('firstname') && $properties['firstname'] !== '') {
            $people->firstname = $properties['firstname'];
        }

        if ($changed('lastname')) {
            $people->lastname = $properties['lastname'];
        }

        if ($people->isDirty(['firstname', 'lastname'])) {
            $people->name = trim($people->firstname . ' ' . $people->lastname);
            $people->withoutWorkflows(fn () => $people->saveOrFail());
        }

        foreach (ContactProperties::CONTACT_TYPES as $name => $type) {
            if ($changed($name)) {
                $this->applyContact($people, $type, $properties[$name], keepDisplaced: $firstLink);
            }
        }

        if (array_filter(ContactProperties::ADDRESS, $changed) !== []) {
            $this->applyAddress($people, $properties, keepDisplaced: $firstLink);
        }
    }

    /**
     * The value becomes the slot of its type. A copy of it elsewhere on the person folds into the slot
     * (its opt-out with it); the value it replaces is kept as an extra contact only on the first link.
     */
    private function applyContact(
        People $people,
        ContactTypeEnum $type,
        string $value,
        bool $keepDisplaced
    ): void {
        $slot = ContactProperties::slot($people, $type);

        if ($value === '') {
            $slot?->delete();

            return;
        }

        if ($slot === null) {
            $people->addContact($type->getName(), $value);

            return;
        }

        $normalized = ContactModel::normalizeValue($value, $type->value);
        $holdsValue = fn (ContactModel $contact): bool => $normalized
            === ContactModel::normalizeValue((string) $contact->value, $type->value);

        if ($holdsValue($slot)) {
            return;
        }

        $copies = $people->contacts()
            ->where('contacts_types_id', $type->value)
            ->whereKeyNot($slot->getKey())
            ->get()
            ->filter($holdsValue);
        $copyOptedOut = $copies->contains(fn (ContactModel $copy): bool => (bool) $copy->is_opt_out);
        $displaced = (string) $slot->value;

        $slot->value = $value;
        $slot->is_opt_out = (int) ($slot->is_opt_out || $copyOptedOut);
        $copies->each(fn (ContactModel $copy) => $copy->delete());
        $slot->saveOrFail();

        if ($keepDisplaced) {
            $people->addContact($type->getName(), $displaced);
        }
    }

    /**
     * HubSpot's address is the person's default one. A cleared address removes it; on the first link
     * a different Kanvas address stays as a non-default one.
     *
     * @param array<string, string> $properties
     */
    private function applyAddress(People $people, array $properties, bool $keepDisplaced): void
    {
        $values = [];

        foreach (ContactProperties::ADDRESS as $name) {
            $values[$name] = $properties[$name];
        }

        $current = $people->getDefaultAddress();

        if (implode('', $values) === '') {
            $current?->delete();

            return;
        }

        if ($current !== null && ! $keepDisplaced) {
            $current->fill($values);
            $current->saveOrFail();

            return;
        }

        $same = $current !== null && array_filter(
            ContactProperties::ADDRESS,
            fn (string $name): bool => trim((string) $current->{$name}) !== $values[$name]
        ) === [];

        if ($same) {
            return;
        }

        if ($current !== null) {
            $current->is_default = 0;
            $current->saveOrFail();
        }

        $people->addAddress(new Address(
            address: $values['address'],
            city: Str::trimToNull($values['city']),
            state: Str::trimToNull($values['state']),
            zip: Str::trimToNull($values['zip']),
            is_default: true,
        ));
    }

    private function byEmail(string $email): ?People
    {
        if ($email === '') {
            return null;
        }

        return PeoplesRepository::getByEmail($email, $this->connection->company, $this->connection->app);
    }

    /**
     * @param array<string, string> $properties
     */
    private function create(array $properties): People
    {
        $contacts = [];

        foreach (ContactProperties::CONTACT_TYPES as $name => $type) {
            if ($properties[$name] !== '') {
                $contacts[] = ['value' => $properties[$name], 'contacts_types_id' => $type->value];
            }
        }

        $createPeople = new CreatePeopleAction(new PeopleData(
            app: $this->connection->app,
            branch: $this->connection->company->defaultBranch,
            user: $this->connection->user,
            firstname: Str::trimToNull($properties['firstname'])
                ?? Str::trimToNull($properties['email'])
                ?? 'HubSpot contact',
            contacts: Contact::collect($contacts, DataCollection::class),
            address: Address::collect([], DataCollection::class),
            lastname: Str::trimToNull($properties['lastname']),
            runWorkflow: false,
            skipDuplicateContactCheck: true,
        ));
        $createPeople->runWorkflow = false;

        return $createPeople->execute();
    }

    /**
     * The link goes and the deletion marker stays: a push skips a marked person, so an erased person
     * is never recreated in HubSpot, by an edit or by the hourly catch-up.
     */
    private function erase(People $people): void
    {
        new ApplyDoNotContactAction($people, 'hubspot', reason: 'Erased in HubSpot (privacy deletion)')->execute();

        $people->firstname = 'Erased';
        $people->lastname = '';
        $people->name = 'Erased';
        $people->withoutWorkflows(fn () => $people->saveOrFail());
        $people->contacts()->get()->each(fn (ContactModel $contact) => $contact->delete());
        $people->address()->get()->each(fn (AddressModel $address) => $address->delete());

        $people->del(CustomFieldEnum::CONTACT_ID->value);
        $people->del(CustomFieldEnum::CONTACT_PUSHED->value);
        HubSpotLink::markDeleted($people, CustomFieldEnum::CONTACT_ID);
    }
}
