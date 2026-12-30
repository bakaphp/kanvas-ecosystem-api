<?php

declare(strict_types=1);

namespace Kanvas\Connectors\DealerAppCenter\Actions;

use Baka\Support\Str;
use Kanvas\Connectors\DealerAppCenter\Support\Vin;

/**
 * One row of PublisherVehicleFeedService into an `importProduct` row. The reverse of
 * MapProductToVehicleAction. The VIN is the product slug and SKU and the variant SKU, as every
 * earlier load used, so a re-run updates the same products instead of adding new ones.
 */
class MapVehicleToProductAction
{
    /**
     * Above this the feed carries a typo, not a car.
     */
    public const float MAX_PRICE = 1_000_000;

    public const float MAX_PRICE_OVER_MSRP = 3.0;

    private const int MANUAL_TRANSMISSION = 2;

    private const array BODY = [
        'sedan' => 'Sedan',
        'coupe' => 'Coupe',
        'hatchback' => 'Hatchback',
        'convertible' => 'Convertible',
        'roadster' => 'Convertible',
        'wagon' => 'Wagon',
        'sport utility' => 'SUV',
        'utility' => 'SUV',
        'suv' => 'SUV',
        'pickup' => 'Pickup',
        'cab' => 'Pickup',
        'van' => 'Van',
        'minivan' => 'Van',
    ];

    private const array FUEL = [
        'plug-in' => 'Plug-In Hybrid',
        'hybrid' => 'Hybrid',
        'mild electric' => 'Hybrid',
        'electric' => 'Electric',
        'diesel' => 'Diesel',
        'flex' => 'Flex Fuel',
        'gas' => 'Gasoline',
    ];

    private const array DRIVETRAIN = [
        'all wheel' => 'AWD',
        'awd' => 'AWD',
        'four wheel' => '4WD',
        '4wd' => '4WD',
        '4x4' => '4WD',
        'front wheel' => 'FWD',
        'fwd' => 'FWD',
        'rear wheel' => 'RWD',
        'rwd' => 'RWD',
    ];

    private const array SPANISH_COLORS = [
        'negro' => 'Black',
        'blanco' => 'White',
        'gris' => 'Gray',
        'plateado' => 'Silver',
        'plata' => 'Silver',
        'rojo' => 'Red',
        'azul' => 'Blue',
        'verde' => 'Green',
        'marron' => 'Brown',
        'marrón' => 'Brown',
        'beige' => 'Beige',
        'crema' => 'Beige',
        'dorado' => 'Gold',
        'amarillo' => 'Yellow',
        'naranja' => 'Orange',
        'vino' => 'Maroon',
    ];

    /**
     * @param array<string, mixed> $vehicle a PublisherVehicleFeedService row
     * @param list<int> $channelIds the company's default channel first: the index reads the price from it
     */
    public function __construct(
        protected array $vehicle,
        protected int $warehouseId,
        protected array $channelIds,
        protected bool $allowWithoutPhotos = false,
        protected bool $allowWithoutPrice = false,
    ) {
    }

    /**
     * Why this vehicle must stay off the site, or null when it can be imported.
     */
    public function skipReason(): ?string
    {
        $price = $this->price();
        $msrp = (float) ($this->vehicle['msrp'] ?? 0);
        $make = $this->text('make');
        $impossiblePrice = $price >= self::MAX_PRICE || ($msrp > 0 && $price > $msrp * self::MAX_PRICE_OVER_MSRP);

        return match (true) {
            ! Vin::isValid($this->vin()) => 'invalid VIN',
            $make === null || is_numeric($make) => 'no make',
            $this->text('model') === null => 'no model',
            ! $this->allowWithoutPrice && ($price === null || $price <= 0) => 'no publisher price',
            $impossiblePrice => 'impossible price',
            ! $this->allowWithoutPhotos && empty($this->vehicle['photos']) => 'no photos',
            default => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(): array
    {
        $vin = $this->vin();
        $name = $this->name();
        $price = (float) $this->price();
        $msrp = (float) ($this->vehicle['msrp'] ?? 0);
        $html = $this->text('description');
        $description = $html !== null ? Str::htmlToText($html) : $name;
        $attributes = $this->attributes();
        $files = $this->files();

        return [
            'name' => $name,
            'slug' => $vin,
            'sku' => $vin,
            'description' => $description,
            'htmlDescription' => $html,
            'isPublished' => true,
            'files' => $files,
            'attributes' => $attributes,
            'categories' => [
                [
                    'name' => $this->text('make'),
                    'code' => $this->text('make'),
                    'is_published' => true,
                    'position' => 1,
                ],
            ],
            'variants' => [
                [
                    'name' => $name,
                    'slug' => $vin,
                    'sku' => $vin,
                    'description' => $description,
                    'price' => $price,
                    'discountPrice' => $msrp,
                    'is_published' => true,
                    'files' => $files,
                    'attributes' => [
                        ...$attributes,
                        ...$this->filled([
                            'date_in_stock' => $this->vehicle['days_stock'] ?? null,
                        ]),
                        ['name' => 'equipments', 'value' => json_encode($this->vehicle['equipments'] ?? [])],
                    ],
                    'warehouses' => [
                        [
                            'id' => $this->warehouseId,
                            'quantity' => 1,
                            'price' => $price,
                        ],
                    ],
                    'channels' => array_map(
                        fn (int $channelId) => [
                            'warehouses_id' => $this->warehouseId,
                            'channels_id' => $channelId,
                            'price' => $price,
                            'discounted_price' => $msrp,
                            'is_published' => true,
                        ],
                        $this->channelIds
                    ),
                ],
            ],
        ];
    }

    public function vin(): string
    {
        return Vin::normalize($this->vehicle['vin'] ?? null);
    }

    public function price(): ?float
    {
        return isset($this->vehicle['publisher_price']) ? (float) $this->vehicle['publisher_price'] : null;
    }

    protected function name(): string
    {
        return trim(implode(' ', array_filter([
            $this->vehicle['year'] ?? null,
            $this->text('make'),
            $this->text('model'),
            $this->text('trim'),
        ])));
    }

    /**
     * Both `milleage` (the name the site reads today) and `mileage` are written until the site
     * moves to the correct one; `odometer`, `color` and `drivetrain` are the site's facets.
     *
     * @return list<array{name: string, value: mixed}>
     */
    protected function attributes(): array
    {
        $mileage = (int) ($this->vehicle['milleage'] ?? 0);
        $exteriorColor = $this->exteriorColor();

        return [
            ...$this->filled([
                'year' => isset($this->vehicle['year']) ? (int) $this->vehicle['year'] : null,
                'make' => $this->text('make'),
                'model' => $this->text('model'),
                'trim' => $this->text('trim'),
                'new' => (int) ($this->vehicle['condition'] ?? 0) === 1 ? 'new' : 'used',
                'stock_number' => $this->text('stock_number'),
                'body' => $this->match(self::BODY, $this->vehicle['body_style'] ?? null),
                'transmission' => $this->transmission(),
                'exterior_color' => $exteriorColor,
                'color' => $this->genericColor() ?? $exteriorColor,
                'interior_color' => $this->color($this->vehicle['interior_color'] ?? null),
                'engine' => $this->engine(),
                'engine_type' => $this->text('engine_type'),
                'fuel_type' => $this->match(self::FUEL, $this->vehicle['fuel_type'] ?? null),
                'drivetrain' => $this->match(self::DRIVETRAIN, $this->vehicle['driver_train'] ?? null),
                'door_count' => ((int) ($this->vehicle['door_count'] ?? 0)) ?: null,
                'city_miles_per_gallon' => ((int) ($this->vehicle['city_miles_per_gallon'] ?? 0)) ?: null,
                'highway_miles_per_gallon' => ((int) ($this->vehicle['highway_miles_per_gallon'] ?? 0)) ?: null,
                'dealer_address' => $this->dealerAddress(),
                'dealer_city' => $this->text('rooftop_city'),
                'dealer_zip' => $this->text('rooftop_zip'),
                'dealer_phone' => $this->text('rooftop_phone'),
            ]),
            ['name' => 'mileage', 'value' => $mileage],
            ['name' => 'milleage', 'value' => $mileage],
            ['name' => 'odometer', 'value' => $mileage],
            ['name' => 'internet_special', 'value' => (int) ($this->vehicle['internet_special'] ?? false)],
            ['name' => 'sold', 'value' => 0],
        ];
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return list<array{name: string, value: mixed}>
     */
    protected function filled(array $values): array
    {
        $attributes = [];
        foreach ($values as $name => $value) {
            if ($value !== null && $value !== '') {
                $attributes[] = ['name' => $name, 'value' => $value];
            }
        }

        return $attributes;
    }

    /**
     * @return list<array{url: string, name: string}>
     */
    protected function files(): array
    {
        return array_map(
            fn (string $url, int $position) => [
                'url' => $url,
                'name' => basename((string) parse_url($url, PHP_URL_PATH)) ?: 'image' . $position . '.jpg',
            ],
            $this->vehicle['photos'] ?? [],
            array_keys($this->vehicle['photos'] ?? [])
        );
    }

    /**
     * The description reads "Engine: 2.0L DOHC ... -inc: <equipment>"; the site shows the part between.
     */
    protected function engine(): ?string
    {
        return Str::trimToNull(preg_replace(
            ['/^\s*Engine:\s*/i', '/\s+-inc:.*$/is'],
            '',
            (string) ($this->vehicle['engine_description'] ?? '')
        ));
    }

    protected function dealerAddress(): ?string
    {
        return Str::trimToNull(implode(', ', array_filter([
            $this->text('rooftop_address'),
            $this->text('rooftop_address2'),
        ])));
    }

    /**
     * dealer-api stores automatic for most cars whose trim says "Manual".
     */
    protected function transmission(): string
    {
        $isManual = (int) ($this->vehicle['transmission'] ?? 0) === self::MANUAL_TRANSMISSION
            || preg_match('/\bmanual\b/i', (string) ($this->vehicle['trim'] ?? '')) === 1;

        return $isManual ? 'Manual' : 'Automatic';
    }

    protected function exteriorColor(): ?string
    {
        return $this->color($this->vehicle['exterior_color'] ?? null)
            ?? $this->genericColor()
            ?? $this->colorFromDescription();
    }

    protected function genericColor(): ?string
    {
        return $this->color($this->vehicle['exterior_generic_color'] ?? null);
    }

    /**
     * Dealers write the color after the title: "2021 Toyota Camry SE, Black, Unidad ...".
     */
    protected function colorFromDescription(): ?string
    {
        $text = Str::htmlToText((string) ($this->vehicle['description'] ?? ''));

        if (! preg_match('/^\d{4}\s[^,\n]+,\s*([\p{L}][\p{L} .\-\/]{1,30}?)\s*(?:,|\.|\n|$)/u', $text, $matches)) {
            return null;
        }

        $candidate = trim($matches[1]);

        $isSalesCopy = preg_match('/\b(unidad|nuev|usad|transmisi|financ)/iu', $candidate) === 1;

        if (str_word_count($candidate) > 3 || $isSalesCopy) {
            return null;
        }

        return $this->color($candidate);
    }

    protected function text(string $key): ?string
    {
        return Str::trimToNull(isset($this->vehicle[$key]) ? (string) $this->vehicle[$key] : null);
    }

    protected function color(?string $value): ?string
    {
        $value = Str::trimToNull($value);

        if ($value === null) {
            return null;
        }

        return self::SPANISH_COLORS[mb_strtolower($value)] ?? ucwords(mb_strtolower($value));
    }

    /**
     * @param array<string, string> $map lowercase fragment => normalized value, most specific first
     */
    protected function match(array $map, ?string $value): ?string
    {
        $value = Str::trimToNull($value);

        if ($value === null) {
            return null;
        }

        $lower = mb_strtolower($value);
        foreach ($map as $fragment => $normalized) {
            if (str_contains($lower, $fragment)) {
                return $normalized;
            }
        }

        return null;
    }
}
