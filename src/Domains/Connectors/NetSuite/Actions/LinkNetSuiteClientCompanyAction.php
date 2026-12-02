<?php

declare(strict_types=1);

namespace Kanvas\Connectors\NetSuite\Actions;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Illuminate\Support\Facades\Log;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\NetSuite\Enums\CustomFieldEnum;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Organizations\Actions\LinkOrganizationToCompanyAction;
use Kanvas\Guild\Organizations\Models\Organization;

/**
 * A NetSuite customer can be two records here: the Organization on the seller's books (invoices, sales orders,
 * customer POs) and the company its people log into the B2B portal with. Both carry the customer's NetSuite id;
 * this writes the platform link between them, so nothing outside the connector ever has to read that id.
 * Whichever of the two syncs runs second makes the link. A company already linked to another organization is
 * left as it is.
 */
class LinkNetSuiteClientCompanyAction
{
    public function __construct(
        protected readonly AppInterface $app,
        protected readonly CompanyInterface $seller,
    ) {
    }

    public function fromOrganization(Organization $organization, string $customerId): void
    {
        if ($organization->linked_companies_id !== null) {
            return;
        }

        /** @var Companies|null $client */
        $client = Companies::getByCustomField(CustomFieldEnum::NET_SUITE_CUSTOMER_ID->value, $customerId);

        if ($client !== null) {
            $this->link($organization, $client);
        }
    }

    public function fromCompany(Companies $client, string $customerId): void
    {
        /** @var Organization|null $organization */
        $organization = Organization::getByCustomFieldTransactionSafe(
            CustomFieldEnum::NET_SUITE_CUSTOMER_ID->value,
            $customerId,
            $this->seller
        );

        if ($organization !== null && $organization->linked_companies_id === null) {
            $this->link($organization, $client);
        }
    }

    private function link(Organization $organization, Companies $client): void
    {
        if ($client->getId() === $this->seller->getId()) {
            return;
        }

        try {
            new LinkOrganizationToCompanyAction($organization, $client)->execute();
        } catch (ValidationException $e) {
            Log::info('NetSuite client company not linked', [
                'organization_id' => $organization->getId(),
                'companies_id' => $client->getId(),
                'reason' => $e->getMessage(),
            ]);
        }
    }
}
