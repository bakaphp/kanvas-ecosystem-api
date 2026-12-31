<?php

declare(strict_types=1);

namespace Kanvas\Souk\Enums;

enum ConfigurationEnum: string
{
    case COMPANY_CUSTOM_CHANNEL_PRICING = 'souk_company_custom_channel_pricing';
    case SEND_NEW_ORDER_NOTIFICATION = 'souk_send_new_order_notification';
    case SEND_NEW_ORDER_TO_OWNER_NOTIFICATION = 'souk_send_new_order_to_owner_notification';
    case USE_B2B_COMPANY_GROUP = 'USE_B2B_COMPANY_GROUP';
    case ORDER_REPORTS_BY_PERMISSION = 'souk_order_reports_by_permission';
    case B2B_GLOBAL_COMPANY = 'B2B_GLOBAL_COMPANY';
    case ALLOW_CROSS_COMPANY_VARIANTS = 'souk_allow_cross_company_variants';
    case EVENT_LARAVEL_CART_ADDED = 'LaravelCart.Added';
    case EVENT_LARAVEL_CART_UPDATED = 'LaravelCart.Updated';
    case CHECK_EXPIRED_ORDERS = 'souk_check_expired_orders';
    case SEND_EXPIRING_ORDER_NOTIFICATION = 'souk_send_expiring_order_notification';
    case EXPIRING_ORDER_NOTIFICATION_MINUTES = 'souk_expiring_order_notification_minutes';
    case SEND_EXPIRED_ORDER_FINISHED_NOTIFICATION = 'souk_send_expired_order_finished_notification';
    case ALLOW_NO_PAYMENT_ORDER = 'allow_no_payment_order';
    case VALIDATE_METADATA_DUPLICATED_ENABLED = 'validate_metadata_duplicated_enabled';
    case CANCEL_STALE_PAYMENTS = 'souk_cancel_stale_payments';
    case STALE_PAYMENT_TTL_MINUTES = 'souk_stale_payment_ttl_minutes';
    case DEFAULT_COMMISSION_RATE = 'default_commission_rate';
    case DISABLE_ORDER_ITEM_STOCK_VALIDATION = 'souk_disable_order_item_stock_validation';
    case ENFORCE_EXACT_PAYMENT_AMOUNT = 'souk_enforce_exact_payment_amount';
    case PAYMENT_OPERATIONS_REQUIRE_USER = 'souk_payment_operations_require_user';
    case ALLOW_ORDER_CORRECTION_ON_FINAL_STATUS = 'souk_allow_order_correction_on_final_status';
    case PAYMENT_REPORT_DIGITAL_FEE_RATE = 'souk_payment_report_digital_fee_rate';
    case PAYMENT_REPORT_PHYSICAL_FEE_RATE = 'souk_payment_report_physical_fee_rate';

    /**
     * Where a product lives on the store's own site, as a template: `https://shop.example.com/products/{slug}`
     * (`{id}` also works; a bare base URL gets `/{slug}` appended). Company setting first, app setting as
     * the fallback, so a multi-store app can set one default and let a store override it.
     */
    case STOREFRONT_PRODUCT_URL = 'souk_storefront_product_url';
}
