<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Enums;

use Baka\Support\Str;

/**
 * How an app sells in its stores. An app can start without one and choose it the day it starts charging, but
 * once chosen it never changes: a purchase, a subscription and a restore all live in the store under the
 * library that made them, so an app moved to the other one loses what its users already bought.
 */
enum FactoryBillingEnum: string
{
    case KANVAS_IAP = 'kanvas_iap';
    case REVENUECAT = 'revenuecat';

    /** Said by a person, so loose: "RevenueCat", "revenue cat", "Kanvas IAP", "kanvas", "expo-iap". */
    private const string REVENUECAT_WORDS = '/\brevenue\s?cat\b/i';

    private const string KANVAS_IAP_WORDS = '/\b(kanvas([\s_-]?iap)?|expo[\s-]?iap)\b/i';

    public static function fromArgument(?string $value): ?self
    {
        $value = Str::lower((string) Str::trimToNull($value));

        return match (true) {
            $value === '' => null,
            str_contains($value, 'revenue') => self::REVENUECAT,
            str_contains($value, 'kanvas'),
            str_contains($value, 'iap'),
            str_contains($value, 'native') => self::KANVAS_IAP,
            default => self::tryFrom($value),
        };
    }

    /** One choice named in what a person typed; both, or neither, is no answer. */
    public static function namedIn(string $words): ?self
    {
        $revenueCat = preg_match(self::REVENUECAT_WORDS, $words) === 1;
        $kanvas = preg_match(self::KANVAS_IAP_WORDS, $words) === 1;

        return match (true) {
            $revenueCat && ! $kanvas => self::REVENUECAT,
            $kanvas && ! $revenueCat => self::KANVAS_IAP,
            default => null,
        };
    }

    /**
     * The line a logic step carries while the app has not chosen: work that needs a store purchase waits for
     * the person instead of the builder picking a library, which would choose for good.
     */
    public static function notChosenBrief(): string
    {
        return 'This app has not chosen how it sells yet. If this work needs a store purchase or a subscription, '
            . 'add no store library and no purchase code: reply BLOCKED asking the person to choose Kanvas IAP or '
            . 'RevenueCat.';
    }

    public function label(): string
    {
        return match ($this) {
            self::KANVAS_IAP => 'Kanvas IAP',
            self::REVENUECAT => 'RevenueCat',
        };
    }

    /** The line a builder step carries, so a purchase is never wired through the other library. */
    public function builderBrief(): string
    {
        return 'This app sells through ' . $this->label() . ', chosen by the person and fixed for good: '
            . match ($this) {
                self::KANVAS_IAP => 'purchases go through `expo-iap` and are sent to Kanvas '
                    . '(`createOrderFromAppleInAppPurchase` / `createOrderFromGooglePlayInAppPurchase`), and what the '
                    . 'user owns is read from Kanvas (`currentSubscription`). Never add RevenueCat.',
                self::REVENUECAT => 'purchases and entitlements go through RevenueCat (`react-native-purchases`). '
                    . 'Never add expo-iap or another store library next to it.',
            }
        . ' A purchase is tested only with the stores\' sandbox or StoreKit test setup, never a real card.';
    }
}
