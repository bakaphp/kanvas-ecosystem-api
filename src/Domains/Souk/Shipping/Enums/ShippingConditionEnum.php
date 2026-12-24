<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Enums;

enum ShippingConditionEnum: string
{
    case NAME = 'Shipping';
    case TYPE = 'shipping';
    case TARGET = 'subtotal';
    case PROVIDER = 'provider';
    case SERVICE = 'service';
    case SERVICE_NAME = 'service_name';
    case METHOD_NAME = 'method_name';
    case ESTIMATE_SHIPPING_DATE = 'estimate_shipping_date';
    case DESTINATION = 'destination';
    case QUOTED_AMOUNT = 'quoted_amount';
    case CURRENCY = 'currency';
    case QUOTED_AT = 'quoted_at';
    case BOOKING_META = 'booking_meta';
    case FREE_SHIPPING_REASON = 'free_shipping_reason';
    case CARRIER_AMOUNT = 'carrier_amount';
    case FREE_SHIPPING_RULE_ID = 'free_shipping_rule_id';
    case FREE_SHIPPING_RULE_NAME = 'free_shipping_rule_name';
    case FREE_SHIPPING_COUPON_CODE = 'free_shipping_coupon_code';

    public static function freeShippingValues(array $source): array
    {
        if (! isset($source[self::FREE_SHIPPING_REASON->value])) {
            return [];
        }

        $values = [];

        foreach (self::freeShippingKeys() as $key) {
            $values[$key->value] = $source[$key->value] ?? null;
        }

        return $values;
    }

    private static function freeShippingKeys(): array
    {
        return [
            self::FREE_SHIPPING_REASON,
            self::CARRIER_AMOUNT,
            self::FREE_SHIPPING_RULE_ID,
            self::FREE_SHIPPING_RULE_NAME,
            self::FREE_SHIPPING_COUPON_CODE,
        ];
    }
}
