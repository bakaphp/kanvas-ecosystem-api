<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Services;

use Baka\Support\AllowedClass;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Scribe\SalesOrders\Intake\Contracts\ErpCatalog;
use Kanvas\Scribe\SalesOrders\Intake\Enums\CustomerPoConfigurationEnum;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;

/**
 * The seller's ERP for the intake, by `customer_po_erp`: the company's own setting (written by the PO setup from
 * the integration it has connected), else the app's. A key of `scribe.customer_po_erp_catalogs`, which is also the
 * integration's name. Without one the intake still matches and prices against Kanvas; it only cannot import items,
 * refresh prices or quote.
 */
class CustomerPoErpCatalogs
{
    public static function for(Apps $app, Companies $seller): ?ErpCatalog
    {
        $key = self::keyFor($app, $seller);
        $class = $key !== null ? config('scribe.customer_po_erp_catalogs.' . $key) : null;
        $class = AllowedClass::resolve(is_string($class) ? $class : null, ErpCatalog::class);

        return $class === null ? null : new $class($app, $seller);
    }

    public static function keyFor(Apps $app, Companies $seller): ?string
    {
        $setting = CustomerPoConfigurationEnum::ERP->value;

        foreach ([$seller->get($setting), $app->get($setting)] as $key) {
            if (is_string($key) && config('scribe.customer_po_erp_catalogs.' . $key) !== null) {
                return $key;
            }
        }

        return null;
    }

    /**
     * The first ERP the intake knows that the company has an active integration for.
     */
    public static function connectedKey(Apps $app, Companies $seller): ?string
    {
        foreach (array_keys((array) config('scribe.customer_po_erp_catalogs')) as $key) {
            if (IntegrationsCompany::getActiveByIntegrationName($seller, $app, (string) $key) !== null) {
                return (string) $key;
            }
        }

        return null;
    }
}
