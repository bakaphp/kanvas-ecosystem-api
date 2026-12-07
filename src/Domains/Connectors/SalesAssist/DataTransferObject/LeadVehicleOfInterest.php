<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\DataTransferObject;

use Baka\Support\Str;
use Spatie\LaravelData\Data;

/**
 * The vehicle a lead is interested in, as stored in the lead's `vehicle_of_interest` custom field.
 *
 * Each CRM names the same things differently (year: Elead `yearFrom`/`yearTo`; stock: Reynolds
 * `stock_id`, VinSolution `dealerStockNum`; condition: Reynolds `stock_type`, VinSolution
 * `inventoryType`), and the readers of the custom field (the extension's lead profile, the linked
 * fields its forms prefill from) only know `year`, `stockNumber` and `isNew`. Every connector stores
 * its vehicle through here so they all find it.
 */
class LeadVehicleOfInterest extends Data
{
    /**
     * Stored key => the keys a CRM sends it under, first one with a value wins.
     */
    protected const array FIELD_ALIASES = [
        'vin' => ['vin'],
        'year' => ['year', 'yearTo', 'yearFrom'],
        'make' => ['make'],
        'model' => ['model'],
        'trim' => ['trim'],
        'stockNumber' => ['stockNumber', 'stock_number', 'stock_id', 'dealerStockNum'],
        'mileage' => ['mileage'],
        'condition' => ['stockType', 'stock_type', 'inventoryType'],
    ];

    protected const array NEW_CONDITIONS = ['new', 'n'];
    protected const array USED_CONDITIONS = ['used', 'u', 'pre-owned', 'preowned', 'cpo', 'certified'];

    public function __construct(
        public readonly ?string $vin = null,
        public readonly int $year = 0,
        public readonly ?string $make = null,
        public readonly ?string $model = null,
        public readonly ?string $trim = null,
        public readonly ?string $stockNumber = null,
        public readonly ?int $mileage = null,
        public readonly ?bool $isNew = null,
        /** @var array<string, mixed> the vehicle as the CRM sent it */
        public readonly array $source = [],
    ) {
    }

    /**
     * VinSolution leaves the vehicle's own fields empty when it comes from inventory and puts them
     * under `autoEntity`, so that is read after the top level.
     */
    public static function fromCrm(array $vehicle): self
    {
        $inventory = is_array($vehicle['autoEntity'] ?? null) ? $vehicle['autoEntity'] : [];

        $field = function (string $name) use ($vehicle, $inventory): ?string {
            foreach ([$vehicle, $inventory] as $fields) {
                foreach (self::FIELD_ALIASES[$name] as $alias) {
                    $value = is_scalar($fields[$alias] ?? null) ? Str::trimToNull((string) $fields[$alias]) : null;

                    if ($value !== null && $value !== '0') {
                        return $value;
                    }
                }
            }

            return null;
        };
        $mileage = str_replace(',', '', (string) $field('mileage'));

        return new self(
            vin: $field('vin'),
            year: (int) $field('year'),
            make: $field('make'),
            model: $field('model'),
            trim: $field('trim'),
            stockNumber: $field('stockNumber'),
            mileage: is_numeric($mileage) ? max(0, (int) $mileage) : null,
            isNew: is_bool($vehicle['isNew'] ?? null) ? $vehicle['isNew'] : self::isNewCondition($field('condition')),
            source: $vehicle,
        );
    }

    /**
     * A CRM can hold several vehicles for a lead; the one it marks primary is the lead's, else the first.
     */
    public static function fromCrmList(array $vehicles): self
    {
        $vehicles = array_values(array_filter($vehicles, is_array(...)));

        foreach ($vehicles as $vehicle) {
            if (($vehicle['isPrimary'] ?? false) === true) {
                return self::fromCrm($vehicle);
            }
        }

        return self::fromCrm($vehicles[0] ?? []);
    }

    public function isEmpty(): bool
    {
        return $this->vin === null
            && $this->year === 0
            && $this->make === null
            && $this->model === null
            && $this->stockNumber === null;
    }

    /**
     * The CRM's own keys stay (DriveCentric reads back `_vehicle_crm_id`, VinSolution its
     * `autoEntity`), with the shared ones on top. A shared key the CRM gave no value for is left as
     * the CRM sent it, so nothing a reader already relies on turns into null.
     */
    public function toCustomField(): array
    {
        return [
            ...$this->source,
            ...array_filter(
                [
                    'vin' => $this->vin,
                    'year' => $this->year > 0 ? $this->year : null,
                    'make' => $this->make,
                    'model' => $this->model,
                    'trim' => $this->trim,
                    'stockNumber' => $this->stockNumber,
                    'mileage' => $this->mileage,
                    'isNew' => $this->isNew,
                ],
                fn (mixed $value): bool => $value !== null
            ),
        ];
    }

    private static function isNewCondition(?string $condition): ?bool
    {
        $condition = strtolower((string) $condition);

        return match (true) {
            in_array($condition, self::NEW_CONDITIONS, true) => true,
            in_array($condition, self::USED_CONDITIONS, true) => false,
            default => null,
        };
    }
}
