<?php

declare(strict_types=1);

namespace Kanvas\Connectors\NetSuite\SalesOrderIntake;

use Baka\Users\Contracts\UserInterface;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\NetSuite\Actions\PushOrderToNetSuiteQuoteAction;
use Kanvas\Connectors\NetSuite\Actions\SyncNetSuiteCustomerItemsListAction;
use Kanvas\Connectors\NetSuite\Enums\ConfigurationEnum;
use Kanvas\Connectors\NetSuite\Enums\CustomFieldEnum;
use Kanvas\Connectors\NetSuite\Enums\ImportEntityEnum;
use Kanvas\Connectors\NetSuite\Services\NetSuiteProductService;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Scribe\SalesOrders\Intake\Contracts\ErpCatalog;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Integrations\Imports\Enums\ImportOutcomeEnum;
use Kanvas\Workflow\Integrations\Imports\Importers\ChunkedImporter;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;

/**
 * NetSuite behind the PO intake. A missing item is imported with the same products importer the
 * on-demand import uses (warehouse rows, price refresh), into the company's default location.
 */
class NetSuiteErpCatalog implements ErpCatalog
{
    public function __construct(
        protected Apps $app,
        protected Companies $seller,
    ) {
    }

    public function findItemByUpc(string $upc): ?string
    {
        $records = new NetSuiteProductService($this->app, $this->seller)->searchProductBySKU($upc);
        $itemId = $records[0]->itemId ?? null;

        return is_string($itemId) && $itemId !== '' ? $itemId : null;
    }

    public function importItem(string $erpItemId, UserInterface $user): bool
    {
        $integration = IntegrationsCompany::getActiveByIntegrationName(
            $this->seller,
            $this->app,
            IntegrationsEnum::NETSUITE->value
        );
        $defaultLocation = $this->seller->get(ConfigurationEnum::NET_SUITE_DEFAULT_WAREHOUSE->value);

        if ($integration === null || ! $user instanceof Users || $defaultLocation === null) {
            return false;
        }

        $importer = $integration->importerFor(ImportEntityEnum::PRODUCTS->value, $user);

        if (! $importer instanceof ChunkedImporter) {
            return false;
        }

        $options = $importer->prepare(['location_ids' => [(string) $defaultLocation]]);

        return $importer->importOne($erpItemId, $options) !== ImportOutcomeEnum::SKIPPED;
    }

    public function isClientLinked(Companies $client): bool
    {
        return ! empty($client->get(CustomFieldEnum::NET_SUITE_CUSTOMER_ID->value));
    }

    public function pricesSyncedAt(Companies $client): ?Carbon
    {
        $at = $client->get(CustomFieldEnum::NET_SUITE_ITEMS_LAST_SYNC->value)['at'] ?? null;

        return is_string($at) ? Carbon::parse($at) : null;
    }

    public function refreshClientPrices(Companies $client): void
    {
        new SyncNetSuiteCustomerItemsListAction($this->app, $this->seller, $client)->execute();
    }

    /**
     * Both customer syncs write the id, on the organization and on its portal company; a client synced before
     * the organization sync existed has it only on the company.
     */
    public function customerIdFor(Organization $customer): ?string
    {
        $id = $customer->get(CustomFieldEnum::NET_SUITE_CUSTOMER_ID->value)
            ?: $customer->linkedCompany?->get(CustomFieldEnum::NET_SUITE_CUSTOMER_ID->value);

        return empty($id) ? null : (string) $id;
    }

    /**
     * Always for the customer's own NetSuite customer, named here: the workflow activity reads it from the
     * order user's current company, which for an order made on approval may be another.
     */
    public function pushQuote(Order $order, Organization $customer): string
    {
        $customerId = $this->customerIdFor($customer);

        if ($customerId === null) {
            throw new ValidationException("{$customer->name} is not linked to a NetSuite customer.");
        }

        $result = new PushOrderToNetSuiteQuoteAction($this->app, $this->seller)->execute(
            order: $order,
            netsuiteCustomerId: $customerId,
        );

        if (! $result['success']) {
            throw new ValidationException($result['message']);
        }

        return (string) ($result['data']['netsuite_quote_number'] ?? $result['data']['netsuite_quote_id'] ?? '');
    }
}
