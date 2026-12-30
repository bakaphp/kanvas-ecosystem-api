<?php

declare(strict_types=1);

namespace Kanvas\Connectors\DealerAppCenter\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Kanvas\Connectors\DealerAppCenter\Support\Vin;

/**
 * Reads the vehicles a dealer-api publisher syndicates, straight from the `mydealer` database, with
 * the rules dealer-api itself uses to build that publisher's feed
 * (`Publishers::getSyndicatingVehiclesPopularCriteria` and `Vehicles::getPriceByPublisher`), so the
 * import holds exactly what the publisher's site shows.
 *
 * `$allInventory` drops the publisher's selection (syndication, year and mileage) and keeps only what
 * a listing cannot do without: a selling price and a photo of the car itself. Prices still follow the
 * publisher's order.
 *
 * A rooftop in `$withoutPhotosRooftopIds` / `$withoutPriceRooftopIds` skips that one requirement.
 */
class PublisherVehicleFeedService
{
    public const int DEFAULT_PUBLISHER_ID = 57;

    /**
     * dealer-api's `Prices::SPECIAL_PRICE_ID`: an active internet special goes ahead of every price
     * the publisher's categories allow.
     */
    private const int SPECIAL_PRICE_ID = 8;

    private const int NEW_CONDITION = 1;
    private const int USED_CONDITION = 2;
    private const int MIN_NEW_YEAR = 2023;
    private const int MIN_USED_YEAR = 2019;
    private const int MIN_USED_MILEAGE = 100;
    private const int SELLING_PRICE_ID = 1;
    private const int PRICE_TYPE_ID = 1;

    /**
     * @param list<int> $withoutPhotosRooftopIds
     * @param list<int> $withoutPriceRooftopIds
     */
    public function __construct(
        protected Connection $db,
        protected string $mediaUrl,
        protected int $publisherId = self::DEFAULT_PUBLISHER_ID,
        protected bool $allInventory = false,
        protected array $withoutPhotosRooftopIds = [],
        protected array $withoutPriceRooftopIds = [],
    ) {
    }

    /**
     * @param list<int> $rooftopIds empty for every rooftop
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function vehicles(array $rooftopIds = []): Collection
    {
        $vehicles = $this->eligibleVehiclesQuery()
            ->when($rooftopIds !== [], fn (Builder $query) => $query->whereIn('v.rooftop_id', $rooftopIds))
            ->orderBy('v.id')
            ->get()
            ->map(fn (object $row) => (array) $row)
            ->keyBy('id');

        if ($vehicles->isEmpty()) {
            return collect();
        }

        $priceIds = $this->publisherPriceIds();
        $colors = $this->db->table('colors')->pluck('name', 'id')->all();

        $vehicles->keys()->chunk(1000)->each(function (Collection $ids) use ($vehicles, $priceIds, $colors): void {
            $ids = $ids->all();
            $photos = $this->photos($ids);
            $prices = $this->activePrices($ids);
            $specials = $this->vehiclesWithInternetSpecial($ids);
            $equipments = $this->equipments($ids);

            foreach ($ids as $id) {
                $vehicle = $vehicles[$id];
                $hasSpecial = isset($specials[$id]);
                $vehicles[$id] = [
                    ...$vehicle,
                    'exterior_generic_color' => self::colorName($vehicle['exterior_generic_color'] ?? null, $colors),
                    'interior_generic_color' => self::colorName($vehicle['interior_generic_color'] ?? null, $colors),
                    'photos' => $photos[$id] ?? [],
                    'internet_special' => $hasSpecial,
                    'publisher_price' => self::publisherPrice(
                        $prices[$id] ?? [],
                        $hasSpecial ? [self::SPECIAL_PRICE_ID, ...$priceIds] : $priceIds
                    ),
                    'equipments' => $equipments[$id] ?? [],
                ];
            }
        });

        return $vehicles->values();
    }

    /**
     * The same VIN syndicated by two rooftops would be two records on the site's index: keep the
     * one updated last.
     *
     * @param Collection<int, array<string, mixed>> $vehicles
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function keepLatestPerVin(Collection $vehicles): Collection
    {
        return $vehicles
            ->sortByDesc(fn (array $vehicle) => (string) ($vehicle['updated_at'] ?? $vehicle['created_at'] ?? ''))
            ->unique(fn (array $vehicle) => Vin::normalize($vehicle['vin'] ?? ''))
            ->sortBy('id')
            ->values();
    }

    /**
     * Some dealers' generic colors hold a `colors` id instead of its name.
     *
     * @param array<int, string> $colorNames
     */
    public static function colorName(mixed $color, array $colorNames): ?string
    {
        if (is_numeric($color)) {
            return $colorNames[(int) $color] ?? null;
        }

        return $color === null ? null : (string) $color;
    }

    /**
     * The first price, in priority order, with any active component; its `price` component is the
     * number the site shows. A price whose only active components are a payment or a range has no
     * number to import.
     *
     * @param array<int, array<string, float>> $activeByPrice prices_id => [type name => value]
     * @param list<int> $priceIds
     */
    public static function publisherPrice(array $activeByPrice, array $priceIds): ?float
    {
        foreach ($priceIds as $priceId) {
            if (! empty($activeByPrice[$priceId])) {
                return $activeByPrice[$priceId]['price'] ?? null;
            }
        }

        return null;
    }

    protected function eligibleVehiclesQuery(): Builder
    {
        return $this->db->table('vehicles as v')
            ->leftJoin('rooftops as r', 'r.id', '=', 'v.rooftop_id')
            ->select('v.*')
            ->addSelect(
                'r.address as rooftop_address',
                'r.address2 as rooftop_address2',
                'r.city as rooftop_city',
                'r.zip as rooftop_zip',
                'r.phone as rooftop_phone'
            )
            ->where('v.is_deleted', 0)
            ->where('v.archived', 0)
            ->unless($this->allInventory, $this->publisherSelection(...))
            ->where(
                fn (Builder $query) => $query
                    ->whereIn('v.rooftop_id', $this->withoutPriceRooftopIds)
                    ->orWhereExists(
                        fn (Builder $price) => $price
                            ->from('vehicles_prices as p')
                            ->whereColumn('p.vehicles_id', 'v.id')
                            ->where('p.is_active', 1)
                            ->where('p.value', '>', 0)
                            ->where('p.prices_id', self::SELLING_PRICE_ID)
                            ->where('p.prices_types_id', self::PRICE_TYPE_ID)
                    )
            )
            ->where(
                fn (Builder $query) => $query
                    ->whereIn('v.rooftop_id', $this->withoutPhotosRooftopIds)
                    ->orWhereExists(
                        fn (Builder $media) => $media
                            ->from('vehicle_media as m')
                            ->whereColumn('m.vehicles_id', 'v.id')
                            ->where('m.is_deleted', 0)
                            ->where('m.retake', 0)
                            ->where('m.is_stock', 0)
                    )
            );
    }

    protected function publisherSelection(Builder $query): Builder
    {
        return $query
            ->where(
                fn (Builder $query) => $query
                    ->where(
                        fn (Builder $new) => $new
                            ->where('v.condition', self::NEW_CONDITION)
                            ->where('v.year', '>=', self::MIN_NEW_YEAR)
                    )
                    ->orWhere(
                        fn (Builder $used) => $used
                            ->where('v.condition', self::USED_CONDITION)
                            ->where('v.year', '>=', self::MIN_USED_YEAR)
                            ->where('v.milleage', '>', self::MIN_USED_MILEAGE)
                    )
            )
            ->whereExists(
                fn (Builder $query) => $query
                    ->from('vehicles_publisher_history as ph')
                    ->whereColumn('ph.vehicles_id', 'v.id')
                    ->where('ph.is_deleted', 0)
                    ->where('ph.active', 1)
                    ->where('ph.publishers_id', $this->publisherId)
            );
    }

    /**
     * @return list<int>
     */
    protected function publisherPriceIds(): array
    {
        return $this->db->table('publishers_categories_prices as pcp')
            ->join(
                'publishers_categories_associations as pca',
                'pca.publishers_categories_id',
                '=',
                'pcp.publishers_categories_id'
            )
            ->where('pca.publishers_id', $this->publisherId)
            ->groupBy('pcp.prices_id')
            ->orderByRaw('MIN(pcp.priority)')
            ->pluck('pcp.prices_id')
            ->map(fn (mixed $id) => (int) $id)
            ->all();
    }

    /**
     * The unit's own photos, in the order the dealer set. Stock (catalog) images are never the car.
     *
     * @param list<int> $vehicleIds
     *
     * @return array<int, list<string>>
     */
    protected function photos(array $vehicleIds): array
    {
        $baseUrl = rtrim($this->mediaUrl, '/');

        return $this->db->table('vehicle_media')
            ->select(['vehicles_id', 'dir', 'name', 'ext'])
            ->whereIn('vehicles_id', $vehicleIds)
            ->where('is_deleted', 0)
            ->where('retake', 0)
            ->where('is_stock', 0)
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->groupBy('vehicles_id')
            ->map(
                fn (Collection $media) => $media
                    ->map(fn (object $photo) => sprintf(
                        '%s/%s/%s%s',
                        $baseUrl,
                        trim((string) $photo->dir, '/'),
                        $photo->name,
                        $photo->ext
                    ))
                    ->values()
                    ->all()
            )
            ->all();
    }

    /**
     * @param list<int> $vehicleIds
     *
     * @return array<int, array<int, array<string, float>>>
     */
    protected function activePrices(array $vehicleIds): array
    {
        $prices = [];

        $this->db->table('vehicles_prices as p')
            ->join('prices_types as t', 't.id', '=', 'p.prices_types_id')
            ->select(['p.vehicles_id', 'p.prices_id', 't.name', 'p.value'])
            ->whereIn('p.vehicles_id', $vehicleIds)
            ->where('p.is_active', 1)
            ->get()
            ->each(function (object $row) use (&$prices): void {
                $prices[(int) $row->vehicles_id][(int) $row->prices_id][$row->name] = (float) $row->value;
            });

        return $prices;
    }

    /**
     * @param list<int> $vehicleIds
     *
     * @return array<int, true>
     */
    protected function vehiclesWithInternetSpecial(array $vehicleIds): array
    {
        return $this->db->table('internet_special')
            ->whereIn('vehicles_id', $vehicleIds)
            ->where('active', 1)
            ->where('is_deleted', 0)
            ->distinct()
            ->pluck('vehicles_id')
            ->mapWithKeys(fn (mixed $id) => [(int) $id => true])
            ->all();
    }

    /**
     * @param list<int> $vehicleIds
     *
     * @return array<int, list<array<string, mixed>>>
     */
    protected function equipments(array $vehicleIds): array
    {
        return $this->db->table('vehicle_equipment as ve')
            ->leftJoin('equipment as e', 'e.id', '=', 've.equipment_id')
            ->select([
                've.vehicles_id',
                've.category',
                've.custom_description',
                'e.description',
                've.is_custom',
                've.is_highlight',
                've.opt_code',
            ])
            ->whereIn('ve.vehicles_id', $vehicleIds)
            ->where('ve.is_on', 1)
            ->where('ve.is_deleted', 0)
            ->orderByDesc('ve.weight')
            ->get()
            ->groupBy('vehicles_id')
            ->map(
                fn (Collection $rows) => $rows
                    ->map(fn (object $row) => [
                        'category' => (int) $row->category,
                        'description' => $row->custom_description ?: $row->description,
                        'is_custom' => (int) $row->is_custom,
                        'is_highlight' => (int) $row->is_highlight,
                        'opt_code' => $row->opt_code,
                    ])
                    ->values()
                    ->all()
            )
            ->all();
    }
}
