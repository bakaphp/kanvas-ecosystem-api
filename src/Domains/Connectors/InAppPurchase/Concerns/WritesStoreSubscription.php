<?php

declare(strict_types=1);

namespace Kanvas\Connectors\InAppPurchase\Concerns;

use Baka\Contracts\AppInterface;
use Kanvas\Connectors\InAppPurchase\Enums\StoreProviderEnum;
use Kanvas\Subscription\Subscriptions\Models\AppsStripeCustomer;
use Laravel\Cashier\Subscription as CashierSubscription;

trait WritesStoreSubscription
{
    /**
     * @return array<string, int|string>
     */
    protected function storeCustomerKey(AppInterface $app, int $userId, StoreProviderEnum $provider): array
    {
        return [
            'apps_id' => $app->getId(),
            'companies_id' => 0,
            'users_id' => $userId,
            'provider' => $provider->value,
        ];
    }

    /**
     * Status, dates and quantity follow each store's own rules, so only the lineage's identity is set here.
     */
    protected function assignStoreLineage(
        ?CashierSubscription $subscription,
        AppsStripeCustomer $customer,
        string $storeId,
        string $productId
    ): CashierSubscription {
        $subscription ??= new CashierSubscription();
        $subscription->apps_stripe_customer_id = $customer->getId();
        $subscription->type = $customer->provider . ':' . $productId;
        $subscription->stripe_id = $storeId;
        $subscription->stripe_price = $productId;

        return $subscription;
    }
}
