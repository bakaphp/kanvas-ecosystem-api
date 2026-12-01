<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Contracts;

use Baka\Users\Contracts\UserInterface;
use Illuminate\Support\Carbon;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Souk\Orders\Models\Order;

/**
 * What the PO intake needs from the seller's ERP. The domain never names a vendor: the connector
 * implements this and `config/scribe.php` picks it by the app's `customer_po_erp` setting.
 */
interface ErpCatalog
{
    /**
     * The ERP's own id for the item with this barcode, or null when the ERP has none.
     */
    public function findItemByUpc(string $upc): ?string;

    /**
     * Brings the ERP item into Kanvas (product, variant, warehouse rows, price). False when it could not.
     */
    public function importItem(string $erpItemId, UserInterface $user): bool;

    /**
     * Whether the client is a customer the ERP knows, i.e. has a price list of its own.
     */
    public function isClientLinked(Companies $client): bool;

    /**
     * When the client's own prices were last copied from the ERP into their channel.
     */
    public function pricesSyncedAt(Companies $client): ?Carbon;

    public function refreshClientPrices(Companies $client): void;

    /**
     * Sends the order to the ERP as a quote for that customer and returns the quote's number. The customer is
     * the seller's own client, with or without a portal company. Safe to call again: an order already quoted is
     * not quoted twice. Throws when the ERP refused it or does not know the customer.
     */
    public function pushQuote(Order $order, Organization $customer): string;
}
