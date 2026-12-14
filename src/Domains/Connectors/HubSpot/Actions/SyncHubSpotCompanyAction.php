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
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Guild\Organizations\Services\OrganizationNameNormalizerService;

/**
 * HubSpot company → Organization. Inbound only: Kanvas organizations are not sent to HubSpot.
 *
 * - The HubSpot id is the only identity. An unlinked company always gets its own organization, never
 *   one matched by name: HubSpot allows two companies with one name, and a name match would let one
 *   company take another's organization. A namesake already in Kanvas is left to the duplicate check
 *   every new organization runs.
 * - After that, what HubSpot changed since the last sync (HubSpotPushedState) is written. A name is
 *   never cleared.
 * - The company's contacts that are already People are added to the organization; nobody is removed.
 * - A company deleted in HubSpot keeps its organization; the link gets a marker.
 */
final class SyncHubSpotCompanyAction
{
    private const int MAX_MERGE_HOPS = 10;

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
        $organization = $this->followMerge($organization);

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
            $organization = $this->create($properties);
            $this->apply($organization, $properties, []);
        }

        $this->connection->links()->set($organization, CustomFieldEnum::COMPANY_ID, $this->companyId);
        HubSpotPushedState::write($organization, CustomFieldEnum::COMPANY_PUSHED, $properties);
        $this->addLinkedPeople($organization);

        return $organization;
    }

    /**
     * A Kanvas merge soft-deletes the organization it merges away, link and all, and the sync would stop
     * there. The link moves to the survivor, with what HubSpot last sent so only real changes are
     * written, unless the survivor is already another HubSpot company's: two companies never share an
     * organization, so this one gets its own again. The merged-away row loses the link either way, since
     * a lookup returns the oldest row holding it. An organization deleted without a merge stays deleted.
     */
    private function followMerge(?Organization $organization): ?Organization
    {
        if ($organization === null
            || HubSpotLink::isLive($organization)
            || $organization->merged_into_organization_id === null
        ) {
            return $organization;
        }

        $survivor = $this->survivorOf($organization);
        $survivorCompany = $survivor === null
            ? null
            : $this->connection->links()->objectId($survivor, CustomFieldEnum::COMPANY_ID);
        $anotherCompanys = $survivorCompany !== null && $survivorCompany !== $this->companyId;
        $pushed = HubSpotPushedState::read($organization, CustomFieldEnum::COMPANY_PUSHED);

        $organization->del(CustomFieldEnum::COMPANY_ID->value);
        $organization->del(CustomFieldEnum::COMPANY_PUSHED->value);
        HubSpotLink::clearDeleted($organization, CustomFieldEnum::COMPANY_ID);

        if ($survivor === null || $anotherCompanys) {
            return null;
        }

        $this->connection->links()->set($survivor, CustomFieldEnum::COMPANY_ID, $this->companyId);
        HubSpotPushedState::write($survivor, CustomFieldEnum::COMPANY_PUSHED, $pushed);

        return $survivor;
    }

    /**
     * The live end of a merge chain (A merged into B, B later into C).
     */
    private function survivorOf(Organization $organization): ?Organization
    {
        $current = $organization;

        for ($hop = 0; $hop < self::MAX_MERGE_HOPS && $current->merged_into_organization_id !== null; $hop++) {
            $current = Organization::query()->whereKey($current->merged_into_organization_id)->first();

            if ($current === null || HubSpotLink::isLive($current)) {
                return $current;
            }
        }

        return null;
    }

    /**
     * Created here rather than through CreateOrganizationAction, which reuses an organization of the
     * same name.
     *
     * @param array<string, string> $properties
     */
    private function create(array $properties): Organization
    {
        $name = Str::trimToNull($properties['name'])
            ?? Str::trimToNull($properties['domain'])
            ?? 'HubSpot company ' . $this->companyId;

        $organization = new Organization();
        $organization->name = $this->organizationName($name);
        $organization->companies_id = $this->connection->company->getId();
        $organization->apps_id = $this->connection->app->getId();
        $organization->users_id = $this->connection->user->getId();
        $organization->withoutWorkflows(fn () => $organization->saveOrFail());

        // Linked before anything else can fail: an unlinked organization would make the retry create another.
        // One transaction can't hold both writes, the organization and its custom field live in two databases.
        $this->connection->links()->set($organization, CustomFieldEnum::COMPANY_ID, $this->companyId);

        return $organization;
    }

    /**
     * @param array<string, string> $properties what HubSpot holds now
     * @param array<string, mixed> $previous what it held at the last sync; empty for a new organization
     */
    private function apply(Organization $organization, array $properties, array $previous): void
    {
        $changed = fn (string $name): bool => $properties[$name] !== (string) ($previous[$name] ?? '');

        if ($properties['name'] !== '' && $changed('name')) {
            $organization->name = $this->organizationName($properties['name']);
        }

        if ($changed('phone')) {
            $organization->phone = Str::trimToNull($properties['phone']);
        }

        $address = CompanyProperties::addressLine($properties);

        if ($address !== CompanyProperties::addressLine(CompanyProperties::from($previous))) {
            $organization->address = Str::trimToNull($address);
        }

        if ($organization->isDirty()) {
            $organization->withoutWorkflows(fn () => $organization->saveOrFail());
        }
    }

    private function organizationName(string $name): string
    {
        return Str::limit(OrganizationNameNormalizerService::normalize($name), 128, '');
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
