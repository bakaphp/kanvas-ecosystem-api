<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Enums;

use Baka\Contracts\AppInterface;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;

/**
 * Settings of the customer PO intake: app settings, except `customer_po_erp`, which a company sets for itself.
 */
enum CustomerPoConfigurationEnum: string
{
    case LLM_CONFIG = 'customer_po_llm_config_id';
    case MODEL = 'customer_po_model';
    case PRICE_MAX_AGE_HOURS = 'customer_po_price_max_age_hours';
    case MAX_ERP_IMPORTS = 'customer_po_max_erp_pulls';

    /**
     * Which ERP backs the intake, a key of `scribe.customer_po_erp_catalogs` (e.g. `netsuite`): a company setting
     * written by the PO setup, with the app setting as the fallback (CustomerPoErpCatalogs::keyFor()).
     */
    case ERP = 'customer_po_erp';

    /**
     * Where a person reviews a customer PO's sales order, with `{id}` for its id
     * (e.g. https://admin/sales-orders/{id}).
     */
    case REVIEW_URL = 'customer_po_review_url';

    public static function reviewUrlFor(SalesOrder $salesOrder): ?string
    {
        $template = $salesOrder->app->get(self::REVIEW_URL->value);

        return is_string($template) && $template !== ''
            ? str_replace('{id}', (string) $salesOrder->getId(), $template)
            : null;
    }

    /**
     * The numeric settings, with their defaults when the app sets nothing.
     */
    public function intFor(AppInterface $app): int
    {
        $default = match ($this) {
            self::PRICE_MAX_AGE_HOURS => 48,
            self::MAX_ERP_IMPORTS => 20,
            default => 0,
        };

        $value = $app->get($this->value);

        return is_numeric($value) ? (int) $value : $default;
    }
}
