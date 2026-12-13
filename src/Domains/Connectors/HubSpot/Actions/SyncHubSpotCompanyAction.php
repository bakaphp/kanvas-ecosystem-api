<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Actions;

use Baka\Support\Str;
use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;
use Kanvas\Connectors\HubSpot\Enums\ObjectTypeEnum;
use Kanvas\Connectors\HubSpot\Exceptions\HubSpotApiException;
use Kanvas\Connectors\HubSpot\Mapping\CompanyProperties;
use Kanvas\Connectors\HubSpot\Support\HubSpotAssociations;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnection;
use Kanvas\Connectors\HubSpot\Support\HubSpotLink;
use Kanvas\Connectors\HubSpot\Support\HubSpotPushedState;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Organizations\Actions\CreateOrganizationAction;
use Kanvas\Guild\Organizations\DataTransferObject\Organization as OrganizationData;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Guild\Organizations\Services\OrganizationNameNormalizerService;

/**
 * HubSpot company → Organization. Inbound only: Kanvas organizations are not sent to HubSpot.
 *
 * - An unlinked company is matched to the company's organization of the same name before one is
 *   created; on that first link HubSpot only fills what the organization is missing.
 * - After that, what HubSpot changed since the last sync (HubSpotPushedState) is written. A name is
 *   never cleared.
 * - The company's contacts that are already People are added to the organization; nobody is removed.
 * - A company deleted in HubSpot keeps its organization; the link gets a marker.
 */
final class SyncHubSpotCompanyAction
{
    /**
     * @param list<array<string, mixed>> $events
     */
    public function __construct(
        private readonly HubSpotConnection $connection,
        private readonly string $companyId,
        private readonly array $events = [],
    ) {
    }

    public function execute(): ?Organization
    {
        $organization = $this->connection->links()->repointMerged(
            Organization::class,
            CustomFieldEnum::COMPANY_ID,
            $this->events,
            $this->companyId
        );

        try {
            $company = $this->connection->client->get(
                '/crm/v3/objects/companies/' . rawurlencode($this->companyId),
                ['properties' => implode(',', CompanyProperties::NAMES)]
            );
        } catch (HubSpotApiException $e) {
            if (! $e->isNotFound()) {
                throw $e;
            }

            if ($organization instanceof Organization) {
                HubSpotLink::markDeleted($organization, CustomFieldEnum::COMPANY_ID);
            }

            return null;
        }

        if ($organization instanceof Organization && ! HubSpotLink::isLive($organization)) {
            return null;
        }

        $properties = CompanyProperties::from((array) ($company['properties'] ?? []));

        if ($organization instanceof Organization) {
            HubSpotLink::clearDeleted($organization, CustomFieldEnum::COMPANY_ID);
            $previous = HubSpotPushedState::read($organization, CustomFieldEnum::COMPANY_PUSHED);
            $this->apply($organization, $properties, $previous);
        } else {
            $organization = $this->matchOrCreate($properties);
            $this->apply($organization, $properties, []);
        }

        $this->connection->links()->set($organization, CustomFieldEnum::COMPANY_ID, $this->companyId);
        HubSpotPushedState::write($organization, CustomFieldEnum::COMPANY_PUSHED, $properties);
        $this->addLinkedPeople($organization);

        return $organization;
    }

    /**
     * A name match is the same party unless that organization is already another HubSpot company's
     * (HubSpot allows two companies with one name, and taking it would move the other company's link)
     * or deleted: the name lookup doesn't skip deleted organizations.
     *
     * @param array<string, string> $properties
     */
    private function matchOrCreate(array $properties): Organization
    {
        $name = Str::trimToNull($properties['name'])
            ?? Str::trimToNull($properties['domain'])
            ?? 'HubSpot company ' . $this->companyId;
        $organization = $this->named($name);

        $taken = $this->connection->links()->objectId($organization, CustomFieldEnum::COMPANY_ID) !== null;

        if ($taken || ! HubSpotLink::isLive($organization)) {
            $organization = $this->named($name . ' #' . $this->companyId);
        }

        return $organization;
    }

    private function named(string $name): Organization
    {
        return new CreateOrganizationAction(new OrganizationData(
            company: $this->connection->company,
            user: $this->connection->user,
            app: $this->connection->app,
            name: $name,
            runWorkflow: false,
        ))->execute();
    }

    /**
     * @param array<string, string> $properties what HubSpot holds now
     * @param array<string, mixed> $previous what it held at the last sync; empty on the first link
     */
    private function apply(Organization $organization, array $properties, array $previous): void
    {
        $firstLink = $previous === [];
        $takes = fn (string $name, ?string $current): bool => $firstLink
            ? $properties[$name] !== '' && Str::trimToNull($current) === null
            : $properties[$name] !== (string) ($previous[$name] ?? '');

        if ($properties['name'] !== '' && $takes('name', $organization->name)) {
            $name = OrganizationNameNormalizerService::normalize($properties['name']);
            $organization->name = Str::limit($name, 128, '');
        }

        if ($takes('phone', $organization->phone)) {
            $organization->phone = Str::trimToNull($properties['phone']);
        }

        $address = CompanyProperties::addressLine($properties);
        $addressChanged = $firstLink
            ? $address !== '' && Str::trimToNull($organization->address) === null
            : $address !== CompanyProperties::addressLine(CompanyProperties::from($previous));

        if ($addressChanged) {
            $organization->address = Str::trimToNull($address);
        }

        if ($organization->isDirty()) {
            $organization->withoutWorkflows(fn () => $organization->saveOrFail());
        }
    }

    private function addLinkedPeople(Organization $organization): void
    {
        $contactIds = HubSpotAssociations::ids(
            $this->connection->client,
            ObjectTypeEnum::COMPANY,
            $this->companyId,
            ObjectTypeEnum::CONTACT
        );

        foreach ($contactIds as $contactId) {
            $person = $this->connection->links()
                ->find(People::class, CustomFieldEnum::CONTACT_ID, $contactId);

            if (HubSpotLink::isLive($person)) {
                $organization->addPeople($person);
            }
        }
    }
}
