<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Enums;

use Illuminate\Support\Arr;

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
    case TIER = 'shipping_tier';
    case TIER_NAME = 'shipping_tier_name';
    case TIER_OFFER_ID = 'shipping_tier_offer_id';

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

    public static function tierValues(array $source): array
    {
        if (! isset($source[self::TIER->value])) {
            return [];
        }

        return [
            self::TIER->value => $source[self::TIER->value],
            self::TIER_NAME->value => $source[self::TIER_NAME->value] ?? null,
            self::TIER_OFFER_ID->value => $source[self::TIER_OFFER_ID->value] ?? null,
        ];
    }

    public static function withoutTierCost(array $shipping): array
    {
        if (! isset($shipping[self::TIER->value])) {
            return $shipping;
        }

        return Arr::except($shipping, [self::QUOTED_AMOUNT->value, self::CARRIER_AMOUNT->value]);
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
