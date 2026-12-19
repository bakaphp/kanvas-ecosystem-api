<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Services;

use Baka\Support\Money;
use Baka\Support\Str;
use Baka\Users\Contracts\UserInterface;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Inventory\Channels\Models\Channels;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Inventory\Variants\Services\VariantPriceService;
use Kanvas\Inventory\Warehouses\Models\Warehouses;
use Kanvas\Scribe\SalesOrders\Intake\Contracts\ErpCatalog;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\MatchedCustomerPoLine;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\ParsedCustomerPoLine;
use Kanvas\Scribe\SalesOrders\Intake\Enums\CustomerPoConfigurationEnum;
use Kanvas\Scribe\SalesOrders\Intake\Enums\CustomerPoLineStatusEnum;
use Throwable;

/**
 * Checks each PO line against the seller's catalog for one client: which product (UPC, then SKU, then the
 * client's own code), how many eaches, the client's price as the B2B portal prices it, and the stock at the
 * default warehouse. Nothing is guessed: what cannot be resolved is flagged for a person.
 */
class CustomerPoLineMatcher
{
    /**
     * Where a client's own item codes are remembered, on its organization in the seller's books:
     * `{code: {variant_id, units_per_pack}}`.
     */
    public const string REFERENCES_FIELD = 'customer_po_item_references';

    private const string PRICE_TOLERANCE = '0.01';

    /**
     * How a client's line is remembered: its own code, else its barcode or SKU, else its description, so
     * a line a person resolved by hand matches the same way on the next PO.
     */
    public static function referenceKey(ParsedCustomerPoLine $line): ?string
    {
        $code = $line->customerCode ?? $line->upc ?? $line->sku;

        if ($code !== null) {
            return Str::lowerTrim($code);
        }

        return $line->description !== null ? 'description:' . sha1(Str::lowerTrim($line->description)) : null;
    }

    public function __construct(
        private readonly Apps $app,
        private readonly Companies $seller,
        private readonly ?ErpCatalog $erp = null,
    ) {
    }

    /**
     * @param list<ParsedCustomerPoLine> $lines
     * @param array<int, Variants> $chosen the product a person named for a line, by the line's position: it is
     *                                     priced and checked like any other, without being looked up by code
     * @return list<MatchedCustomerPoLine>
     */
    public function match(
        array $lines,
        Organization $customer,
        UserInterface $user,
        array $chosen = []
    ): array {
        // No portal company: the customer has no price list of its own and is priced from the catalog.
        $client = $customer->linkedCompany;
        $references = (array) ($customer->get(self::REFERENCES_FIELD) ?? []);
        $toFind = array_values(array_filter(
            $lines,
            static fn (ParsedCustomerPoLine $line): bool => ! isset($chosen[$line->position])
        ));
        $found = $this->findVariants($toFind, $references);
        $found = $this->importMissing(
            $toFind,
            $found,
            $references,
            $client,
            $user
        );

        $warehouse = Warehouses::getDefault($this->seller, $this->app);
        $pricing = new VariantPriceService($this->app, $client);
        $clientLinked = $client === null || ($this->erp?->isClientLinked($client) ?? true);
        $remaining = [];
        $matched = [];

        foreach ($lines as $line) {
            if (! $line->readable) {
                $matched[] = new MatchedCustomerPoLine($line, CustomerPoLineStatusEnum::UNREADABLE, ['unreadable']);

                continue;
            }

            [$variant, $method, $candidates] = isset($chosen[$line->position])
                ? [$chosen[$line->position], 'chosen', []]
                : $this->variantFor($line, $found, $references);

            [$unitsPerPack, $packKnown] = $this->unitsPerPack($line, $references);
            $eaches = (float) $line->quantity * $unitsPerPack;

            if ($variant === null) {
                $stated = $packKnown && $this->totalSettlesThePrice($line, $eaches);

                $matched[] = new MatchedCustomerPoLine(
                    line: $line,
                    status: CustomerPoLineStatusEnum::UNKNOWN_ITEM,
                    flags: match (true) {
                        $candidates !== [] => ['unknown_item', 'ambiguous_item'],
                        $found['too_many_unknown'] => ['unknown_item', 'too_many_unknown_items'],
                        default => ['unknown_item'],
                    },
                    unitsPerPack: $stated ? $unitsPerPack : 1,
                    eaches: $stated ? $eaches : null,
                    requestedEachPrice: $stated ? $this->requestedEachPrice($line, $unitsPerPack) : null,
                    candidates: $candidates,
                );

                continue;
            }

            $flags = [];

            if (! $packKnown) {
                $flags[] = 'needs_confirmation';
                $flags[] = 'pack_guessed';
            }

            $moq = (float) ($variant->getAttributeByName('minimum_order_quantity')?->value ?? 0);
            if ($moq > 1 && fmod($eaches, $moq) !== 0.0) {
                $flags[] = 'needs_confirmation';
                $flags[] = 'not_a_multiple_of_moq';
            }

            $price = $pricing->getPrice($variant);
            $priceSource = $this->isClientChannel($pricing, $client) ? 'client_channel' : 'default';
            $requestedEach = $this->requestedEachPrice($line, $unitsPerPack);

            if ($price <= 0) {
                $flags[] = 'price_missing';
            }

            if (! $clientLinked) {
                $flags[] = 'price_unverified';
                $flags[] = 'client_not_linked_to_erp';
            } elseif ($requestedEach !== null && $this->pricesDiffer($requestedEach, $price)) {
                $flags[] = 'price_mismatch';
            }

            $available = (float) ($variant->variantWarehouses()
                ->where('warehouses_id', $warehouse?->getId())
                ->value('quantity') ?? 0);
            $remaining[$variant->getId()] ??= $available;
            $allocated = min($eaches, max($remaining[$variant->getId()], 0.0));
            $remaining[$variant->getId()] -= $allocated;

            if ($allocated <= 0) {
                $flags[] = 'out_of_stock';
            } elseif ($allocated < $eaches) {
                $flags[] = 'short';
            }

            $matched[] = new MatchedCustomerPoLine(
                line: $line,
                status: CustomerPoLineStatusEnum::worstOf($flags),
                flags: array_values(array_unique($flags)),
                variant: $variant,
                matchMethod: $method,
                unitsPerPack: $unitsPerPack,
                eaches: $eaches,
                requestedEachPrice: $requestedEach,
                price: $price,
                priceSource: $priceSource,
                warehouseId: $warehouse?->getId(),
                available: $available,
                allocated: $allocated,
                minimumOrderQuantity: $moq > 1 ? $moq : null,
            );
        }

        return $this->flagRepeatedItems($matched);
    }

    /**
     * Every variant the lines can name, in one query: by barcode or EAN, by SKU, and the ids the client's
     * references point at.
     *
     * @param list<ParsedCustomerPoLine> $lines
     * @param array<string, mixed> $references
     * @return array{by_code: array<string, array<int, Variants>>, by_id: Collection<int, Variants>, too_many_unknown: bool}
     */
    private function findVariants(array $lines, array $references): array
    {
        $codes = [];
        $referencedIds = [];

        foreach ($lines as $line) {
            array_push($codes, ...array_filter([$line->upc, $line->sku]));
            $referencedIds[] = (int) ($references[self::referenceKey($line) ?? '']['variant_id'] ?? 0);
        }

        $codes = array_values(array_unique($codes));
        $referencedIds = array_values(array_filter(array_unique($referencedIds)));

        $variants = $codes === [] && $referencedIds === []
            ? new Collection()
            : Variants::query()
                ->fromApp($this->app)
                ->fromCompany($this->seller)
                ->notDeleted()
                ->where(
                    fn (Builder $query) => $query
                        ->whereIn('ean', $codes)
                        ->orWhereIn('barcode', $codes)
                        ->orWhereIn('sku', $codes)
                        ->orWhereIn('id', $referencedIds)
                )
                ->get();

        $byCode = [];
        foreach ($variants as $variant) {
            foreach ([$variant->ean, $variant->barcode, $variant->sku] as $code) {
                if (Str::trimToNull($code) !== null) {
                    $byCode[Str::lowerTrim($code)][$variant->getId()] = $variant;
                }
            }
        }

        return ['by_code' => $byCode, 'by_id' => $variants->keyBy('id'), 'too_many_unknown' => false];
    }

    /**
     * UPCs the catalog does not have are looked up in the ERP and imported, up to a cap: past it, so many
     * unknown items almost always means the wrong column was read as the barcode, not a new catalog.
     *
     * @param list<ParsedCustomerPoLine> $lines
     * @param array{by_code: array<string, array<int, Variants>>, by_id: Collection<int, Variants>, too_many_unknown: bool} $found
     * @param array<string, mixed> $references
     * @return array{by_code: array<string, array<int, Variants>>, by_id: Collection<int, Variants>, too_many_unknown: bool}
     */
    private function importMissing(
        array $lines,
        array $found,
        array $references,
        ?Companies $client,
        UserInterface $user
    ): array {
        $missing = [];
        foreach ($lines as $line) {
            [$variant, , $candidates] = $this->variantFor($line, $found, $references);

            if ($line->readable && $line->upc !== null && $variant === null && $candidates === []) {
                $missing[$line->upc] = true;
            }
        }

        if ($missing === [] || $this->erp === null) {
            return $found;
        }

        if (count($missing) > CustomerPoConfigurationEnum::MAX_ERP_IMPORTS->intFor($this->app)) {
            return [...$found, 'too_many_unknown' => true];
        }

        $imported = false;
        foreach (array_keys($missing) as $upc) {
            try {
                $itemId = $this->erp->findItemByUpc((string) $upc);
                $imported = ($itemId !== null && $this->erp->importItem($itemId, $user)) || $imported;
            } catch (Throwable $e) {
                report($e);
            }
        }

        if (! $imported) {
            return $found;
        }

        try {
            if ($client !== null) {
                $this->erp->refreshClientPrices($client);
            }
        } catch (Throwable $e) {
            report($e);
        }

        return $this->findVariants($lines, $references);
    }

    /**
     * A code two products share is never settled by taking the first: the line's other code or the product a
     * person chose for this client before picks one, otherwise the candidates go back for a person to choose.
     *
     * @param array{by_code: array<string, array<int, Variants>>, by_id: Collection<int, Variants>, too_many_unknown: bool} $found
     * @param array<string, mixed> $references
     * @return array{0: ?Variants, 1: ?string, 2: list<Variants>} the variant, how it was found, and the candidates when the code is shared
     */
    private function variantFor(ParsedCustomerPoLine $line, array $found, array $references): array
    {
        $shared = [];

        foreach (['upc' => $line->upc, 'sku' => $line->sku] as $method => $code) {
            $candidates = $code !== null ? ($found['by_code'][Str::lowerTrim($code)] ?? []) : [];

            if (count($candidates) === 1) {
                return [reset($candidates), $method, []];
            }

            $shared = $shared ?: array_values($candidates);
        }

        $referencedId = (int) ($references[self::referenceKey($line) ?? '']['variant_id'] ?? 0);
        $variant = $referencedId > 0 ? $found['by_id']->get($referencedId) : null;

        return $variant !== null ? [$variant, 'customer_reference', []] : [null, null, $shared];
    }

    /**
     * Eaches per PO unit and whether that is known rather than assumed. "2 boxes - 6 items" states the whole
     * line (6), so a box is 3; a reference remembered from an earlier PO wins next; a line total that equals
     * a multiple of quantity × price settles it otherwise.
     *
     * @param array<string, mixed> $references
     * @return array{0: int, 1: bool}
     */
    private function unitsPerPack(ParsedCustomerPoLine $line, array $references): array
    {
        $stated = $line->unitsStatedInLabel();
        $quantity = (float) $line->quantity;

        if ($stated !== null && $quantity > 0 && fmod($stated, $quantity) === 0.0) {
            return [(int) ($stated / $quantity), true];
        }

        if ($line->quantityUnit !== null && preg_match('/^\s*(units?|ea|each|pcs?)\s*$/i', $line->quantityUnit) === 1) {
            return [1, true];
        }

        $remembered = (int) ($references[self::referenceKey($line) ?? '']['units_per_pack'] ?? 0);
        if ($remembered > 0) {
            return [$remembered, true];
        }

        if ($line->unitPrice !== null && $line->unitPrice > 0 && $line->lineTotal !== null && $quantity > 0) {
            // The ratio only proposes the pack size; the total is then checked in exact decimals, because
            // 60 × 2.16 against a total of 129.60 comes out a hair under 1 in floats.
            $units = (int) round($line->lineTotal / ($quantity * $line->unitPrice));

            if ($units >= 1 && $line->totalIsFor($quantity * $units)) {
                return [$units, true];
            }
        }

        return [1, false];
    }

    /**
     * Whether the line total says what the printed price is for, one each or one pack. A line with no product
     * has no price of ours to fall back on, so it is billed in eaches only when the PO itself settles it.
     */
    private function totalSettlesThePrice(ParsedCustomerPoLine $line, float $eaches): bool
    {
        return $line->totalIsFor($eaches) || $line->totalIsFor((float) $line->quantity);
    }

    /**
     * The PO's price for one each: per item unless the line total shows it was per pack.
     */
    private function requestedEachPrice(ParsedCustomerPoLine $line, int $unitsPerPack): ?float
    {
        if ($line->unitPrice === null) {
            return null;
        }

        $perPack = $unitsPerPack > 1 && $line->totalIsFor((float) $line->quantity);

        return $perPack
            ? Money::stored(Money::of($line->unitPrice)->dividedBy($unitsPerPack, 6, RoundingMode::HalfUp))
            : $line->unitPrice;
    }

    private function pricesDiffer(float $asked, float $ours): bool
    {
        return Money::of($asked)->minus(Money::of($ours))->abs()->isGreaterThan(self::PRICE_TOLERANCE);
    }

    private function isClientChannel(VariantPriceService $pricing, ?Companies $client): bool
    {
        $channelId = $pricing->getCurrentChannelId();

        return $channelId !== null && $client !== null && Channels::query()
            ->where('id', $channelId)
            ->where('slug', (string) $client->uuid)
            ->exists();
    }

    /**
     * @param list<MatchedCustomerPoLine> $lines
     * @return list<MatchedCustomerPoLine>
     */
    private function flagRepeatedItems(array $lines): array
    {
        $counts = array_count_values(array_map(
            fn (MatchedCustomerPoLine $line): int => $line->variant?->getId() ?? 0,
            array_filter($lines, fn (MatchedCustomerPoLine $line): bool => $line->isMatched()),
        ));

        return array_map(
            fn (MatchedCustomerPoLine $line): MatchedCustomerPoLine => $line->isMatched()
                && ($counts[$line->variant->getId()] ?? 0) > 1
                ? $line->withFlag('repeated_item')
                : $line,
            $lines,
        );
    }
}
