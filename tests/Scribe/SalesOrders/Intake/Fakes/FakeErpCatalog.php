<?php

declare(strict_types=1);

namespace Tests\Scribe\SalesOrders\Intake\Fakes;

use Baka\Users\Contracts\UserInterface;
use Closure;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Scribe\SalesOrders\Intake\Contracts\ErpCatalog;
use Kanvas\Souk\Orders\Models\Order;

/**
 * An ERP the test scripts: which UPCs it knows, what importing one does, when the client's prices were
 * last synced. Static because the intake builds its own instance from config.
 */
class FakeErpCatalog implements ErpCatalog
{
    /** @var array<string, string> upc → ERP item id */
    public static array $items = [];

    public static ?Closure $onImport = null;

    public static ?Carbon $syncedAt = null;

    public static bool $linked = true;

    public static int $refreshes = 0;

    /** @var list<string> */
    public static array $imported = [];

    /** @var list<array{order_id: int, client_id: ?int}> */
    public static array $quotes = [];

    public static ?string $refuseQuote = null;

    public static ?Closure $onPush = null;

    public function __construct(Apps $app, Companies $seller)
    {
    }

    public static function reset(): void
    {
        self::$items = [];
        self::$onImport = null;
        self::$syncedAt = null;
        self::$linked = true;
        self::$refreshes = 0;
        self::$imported = [];
        self::$quotes = [];
        self::$refuseQuote = null;
        self::$onPush = null;
    }

    public function findItemByUpc(string $upc): ?string
    {
        return self::$items[$upc] ?? null;
    }

    public function importItem(string $erpItemId, UserInterface $user): bool
    {
        self::$imported[] = $erpItemId;

        return self::$onImport !== null && (self::$onImport)($erpItemId);
    }

    public function isClientLinked(Companies $client): bool
    {
        return self::$linked;
    }

    public function pricesSyncedAt(Companies $client): ?Carbon
    {
        return self::$syncedAt;
    }

    public function refreshClientPrices(Companies $client): void
    {
        self::$refreshes++;
    }

    public function pushQuote(Order $order, Organization $customer): string
    {
        if (self::$onPush !== null) {
            (self::$onPush)();
        }

        if (self::$refuseQuote !== null) {
            throw new ValidationException(self::$refuseQuote);
        }

        self::$quotes[] = ['order_id' => $order->getId(), 'client_id' => $customer->linkedCompany?->getId()];

        return 'EST-' . $order->getId();
    }
}
