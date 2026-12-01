<?php

declare(strict_types=1);

namespace Kanvas\Connectors\NetSuite\Actions;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Exception;
use Kanvas\Connectors\NetSuite\Enums\CustomFieldEnum;
use Kanvas\Connectors\NetSuite\Services\NetSuiteCustomerService;
use Kanvas\Inventory\Channels\Actions\CreateChannel;
use Kanvas\Inventory\Channels\DataTransferObject\Channels;
use Kanvas\Inventory\Channels\Models\Channels as ChannelModel;
use Kanvas\Inventory\Variants\Actions\AddVariantToChannelAction;
use Kanvas\Inventory\Variants\DataTransferObject\VariantChannel;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Inventory\Variants\Models\VariantsChannels;

/**
 * This action handles the synchronization of the NetSuite Customer Items List,
 * which essentially represents the products that a specific customer or company
 * has access to, along with their specific pricing. The process involves taking
 * this list of products, locating them within the main B2B company database,
 * and creating a dedicated channel for the customer. This enables the promotion
 * of these products to the customer effectively.
 */
class SyncNetSuiteCustomerItemsListAction
{
    public function __construct(
        protected AppInterface $app,
        protected CompanyInterface $mainAppCompany,
        protected CompanyInterface $buyerCompany,
        protected array $itemPricingList = []
    ) {
    }

    public function execute(): array
    {
        $listOrProductVariantsBarCodeIds = $this->getItemPricingList();

        $channel = new CreateChannel(
            new Channels(
                app: $this->app,
                company: $this->mainAppCompany,
                user: $this->mainAppCompany->user,
                name: $this->buyerCompany->name,
                description: $this->buyerCompany->name . ' channel',
                slug: (string) $this->buyerCompany->uuid
            ),
            $this->mainAppCompany->user
        )->execute();

        $totalProcessed = 0;
        $missed = [];
        $listedVariantIds = [];

        foreach ($listOrProductVariantsBarCodeIds as $item) {
            $barcode = $item['barcode'];
            $price = $item['price'];

            $variant = Variants::fromApp($this->app)
                ->fromCompany($this->mainAppCompany)
                ->where('barcode', $barcode)
                ->first();

            if (! $variant) {
                $missed[] = $barcode;

                continue;
            }

            $variantWarehouse = $variant->variantWarehouses()->firstOrFail();

            $addVariantToChannel = new AddVariantToChannelAction(
                $variantWarehouse,
                $channel,
                VariantChannel::from([
                    'price' => $price,
                    'discounted_price' => $price,
                    'is_published' => $price > 0,
                    'config' => null,
                ])
            );
            $addVariantToChannel->execute();
            $listedVariantIds[] = $variant->getId();
            $totalProcessed++;
        }

        $removed = $this->removePricesNoLongerListed($channel, $listedVariantIds);

        $this->buyerCompany->set(
            CustomFieldEnum::NET_SUITE_ITEMS_LAST_SYNC->value,
            [
                'at' => now()->toISOString(),
                'ns_items' => count($listOrProductVariantsBarCodeIds),
                'processed' => $totalProcessed,
                'not_found' => count($missed),
                'removed' => $removed,
            ]
        );

        return [
            'channel' => $channel->getId(),
            'company' => $this->buyerCompany->getId(),
            'items' => $listOrProductVariantsBarCodeIds,
            'total_items' => count($listOrProductVariantsBarCodeIds),
            'total_processed' => $totalProcessed,
            'total_missed' => count($missed),
            'total_removed' => $removed,
            'products_not_found' => $missed,
        ];
    }

    /**
     * A price the customer no longer has in NetSuite must leave their channel, or it keeps winning over the
     * default price forever. The rows are detached, not soft-deleted: `Variants::channels()` reads the pivot
     * without the `is_deleted` filter, so a soft-deleted row would still price the variant.
     */
    protected function removePricesNoLongerListed(ChannelModel $channel, array $listedVariantIds): int
    {
        $dropped = VariantsChannels::withTrashed()
            ->where('channels_id', $channel->getId())
            ->whereNotIn('products_variants_id', $listedVariantIds)
            ->pluck('products_variants_id')
            ->unique()
            ->all();

        if ($dropped === []) {
            return 0;
        }

        VariantsChannels::withTrashed()
            ->where('channels_id', $channel->getId())
            ->whereIn('products_variants_id', $dropped)
            ->forceDelete();

        Variants::query()
            ->whereIn('id', $dropped)
            ->get()
            ->each(fn (Variants $variant) => $variant->product?->searchable());

        return count($dropped);
    }

    public static function fetchRawItemPricingFromNetSuite(
        AppInterface $app,
        CompanyInterface $mainCompany,
        CompanyInterface $buyerCompany
    ): array {
        $customerId = $buyerCompany->get(CustomFieldEnum::NET_SUITE_CUSTOMER_ID->value);

        if (! $customerId) {
            throw new Exception('Company not linked to NetSuite');
        }

        $service = app(NetSuiteCustomerService::class, ['app' => $app, 'company' => $mainCompany]);
        $customerInfo = $service->getCustomerById($customerId);

        return collect($customerInfo->itemPricingList?->itemPricing ?? [])->map(fn ($item) => [
            'item_display' => $item->item->name ?? '',
            'price' => (float) ($item->price ?? 0),
        ])->all();
    }

    public static function fetchItemPricingFromNetSuite(
        AppInterface $app,
        CompanyInterface $mainCompany,
        CompanyInterface $buyerCompany
    ): array {
        $rawItems = self::fetchRawItemPricingFromNetSuite($app, $mainCompany, $buyerCompany);

        return collect($rawItems)->map(fn (array $item) => [
            'barcode' => $item['item_display'] ?? '',
            'price' => (float) ($item['price'] ?? 0),
        ])->all();
    }

    protected function getItemPricingList(): array
    {
        if (! empty($this->itemPricingList)) {
            return collect($this->itemPricingList)->map(fn (array $item) => [
                'barcode' => $item['item_display'] ?? '',
                'price' => (float) ($item['price'] ?? 0),
            ])->all();
        }

        return self::fetchItemPricingFromNetSuite($this->app, $this->mainAppCompany, $this->buyerCompany);
    }
}
