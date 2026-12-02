<?php

declare(strict_types=1);

namespace Tests\Connectors\NetSuite;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\NetSuite\Enums\CustomFieldEnum;
use Kanvas\Connectors\NetSuite\SalesOrderIntake\NetSuiteErpCatalog;
use Kanvas\Guild\Organizations\Actions\LinkOrganizationToCompanyAction;
use Kanvas\Guild\Organizations\Models\Organization;
use Tests\Connectors\Traits\HasThrowawayCompany;
use Tests\TestCase;

/**
 * A quote goes to the seller's ERP for the seller's customer, whether or not that customer has a portal company.
 */
class NetSuiteErpCatalogTest extends TestCase
{
    use DatabaseTransactions;
    use HasThrowawayCompany;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'crm', 'social'];

    public function testTheNetSuiteCustomerIsFoundOnTheOrganizationThenOnItsPortalCompany(): void
    {
        $app = app(Apps::class);
        $seller = $this->freshCompany();
        $catalog = new NetSuiteErpCatalog($app, $seller);
        $customer = fn (): Organization => Organization::create([
            'apps_id' => $app->getId(),
            'companies_id' => $seller->getId(),
            'users_id' => auth()->id(),
            'name' => 'Customer ' . uniqid(),
        ]);

        $unknown = $customer();
        $this->assertNull($catalog->customerIdFor($unknown), 'A customer the ERP does not know is not quoted there.');

        $noPortal = $customer();
        $noPortal->set(CustomFieldEnum::NET_SUITE_CUSTOMER_ID->value, '501');
        $this->assertSame('501', $catalog->customerIdFor($noPortal), 'No portal company is needed.');

        $portalCompany = $this->freshCompany();
        $portalCompany->set(CustomFieldEnum::NET_SUITE_CUSTOMER_ID->value, '777');
        $syncedBefore = new LinkOrganizationToCompanyAction($customer(), $portalCompany)->execute();
        $this->assertSame('777', $catalog->customerIdFor($syncedBefore), 'An older client has it on its company.');
    }
}
