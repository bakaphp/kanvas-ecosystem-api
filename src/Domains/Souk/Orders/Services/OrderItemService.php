<?php

declare(strict_types=1);

namespace Kanvas\Souk\Orders\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Souk\Enums\ConfigurationEnum;
use Kanvas\Users\Models\Users;
use League\Csv\Reader;

class OrderItemService
{
    public function __construct(
        protected Apps $app,
        protected Users $user,
        protected Companies $currentUserCompany,
    ) {
    }

    public function getOrderItemsFromCsv(UploadedFile $file, int $headerOffset = 1): array
    {
        $csv = Reader::createFromPath($file->getRealPath());
        $csv->setHeaderOffset($headerOffset);
        $csv->skipEmptyRecords();
        $records = $csv->getRecords();
        $results = [];
        foreach ($records as $offset => $record) {
            if ($offset < $headerOffset) {
                continue;
            }

            $quantity = (int) $record['Order Qty'];
            if ($quantity <= 0) {
                continue;
            }

            $variantEAN = $record['Copic Item No/ UPC'];
            if (empty($variantEAN)) {
                continue;
            }

            $results[] = [
                'variant_ean' => $variantEAN,
                'quantity' => $quantity,
            ];
        }

        return $results;
    }

    public function getValidOrderItems(array $orderItems): array
    {
        $validOrderItems = [];
        $errors = [];

        foreach ($orderItems as $orderItem) {
            // App scope only, not company: in B2B the catalog belongs to the supplier, not the buyer's company.
            $variant = Variants::query()
                ->fromApp($this->app)
                ->notDeleted()
                ->where(
                    fn (Builder $query) => $query
                        ->where('ean', $orderItem['variant_ean'])
                        ->orWhere('barcode', $orderItem['variant_ean'])
                )
                ->first();

            if (empty($variant)) {
                $errors[] = "<b>({$orderItem['variant_ean']})</b>: Product does not exist in our inventory.";

                continue;
            }

            $validOrderItems[] = [
                ...$orderItem,
                'variant_id' => $variant->id,
            ];
        }

        return [
            'validItems' => $validOrderItems,
            'errors' => $errors,
        ];
    }

    public function processOrderItems(array $orderItems, int $channelId): array
    {
        $cartItems = [];
        $errors = [];

        $validateStock = ! (bool) $this->app->get(ConfigurationEnum::DISABLE_ORDER_ITEM_STOCK_VALIDATION->value);

        foreach ($orderItems as $orderItem) {
            $variant = Variants::query()
                ->fromApp($this->app)
                ->notDeleted()
                ->where('id', $orderItem['variant_id'])
                ->first();

            if ($variant === null) {
                continue;
            }

            $channel = $variant->variantChannels()->where('channels_id', $channelId)->first();

            $warehouse = $channel?->productVariantWarehouse()->first() ?? $variant->variantWarehouses()->first();
            // @TODO: if we want to validate client minimun quantity the use this
            $minimumOrderQuantity = $warehouse?->config['minimum_quantity'] ?? 0;
            $currentStock = $warehouse?->quantity ?? 0;
            $moq = $variant->getAttributeByName('minimum_order_quantity')?->value ?? 0;
            /**
             * @todo validate overselling
             */
            $barcode = "<b>($variant->barcode)</b>";
            if ($validateStock && $currentStock < $orderItem['quantity']) {
                $errors[] = "$barcode: You only have $currentStock in stock for $variant->name.";

                continue;
            }

            if ($moq > $orderItem['quantity']) {
                $errors[] = "$barcode: $variant->name requires a minimum order of $moq units.";

                continue;
            }

            $cartItems[] = [
                'variant_id' => $variant->id,
                'quantity' => $orderItem['quantity'],
            ];
        }

        return [
            'validItems' => $cartItems,
            'errors' => $errors,
        ];
    }
}
