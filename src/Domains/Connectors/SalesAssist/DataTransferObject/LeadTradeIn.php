<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\DataTransferObject;

use Baka\Support\Str;
use Spatie\LaravelData\Data;

/**
 * The trade-in a CRM holds for a lead, as stored in the lead's `vehicle_trade_id` custom field.
 *
 * Each CRM names the same things differently (payoff: VinSolution `payOff`, DriveCentric
 * `payoffAmount`/`payoff`; mileage: Elead `estimatedMileage`, Reynolds `odometer`), and the readers
 * of the custom field (the linked fields the extension prefills from, the agent tools) only know
 * the VinSolution names. Every connector stores its trade-in through here so they all find it.
 */
class LeadTradeIn extends Data
{
    /**
     * Stored key => the keys a CRM sends it under, first one with a value wins.
     */
    protected const array FIELD_ALIASES = [
        'vin' => ['vin'],
        'year' => ['year'],
        'make' => ['make'],
        'model' => ['model'],
        'trim' => ['trim'],
        'exteriorColor' => ['exteriorColor'],
        'interiorColor' => ['interiorColor'],
        'bodyStyle' => ['bodyStyle'],
        'engineName' => ['engineName'],
        'transmission' => ['transmission'],
        'driveTrain' => ['driveTrain'],
        'doors' => ['doors'],
        'mileage' => ['estimatedMileage', 'mileage', 'odometer'],
        'value' => ['value', 'actualCashValue'],
        'payOff' => ['payOff', 'payoffAmount', 'payoff'],
    ];

    public function __construct(
        public readonly ?string $vin = null,
        public readonly int $year = 0,
        public readonly ?string $make = null,
        public readonly ?string $model = null,
        public readonly ?string $trim = null,
        public readonly ?string $exteriorColor = null,
        public readonly ?string $interiorColor = null,
        public readonly ?string $bodyStyle = null,
        public readonly ?string $engineName = null,
        public readonly ?string $transmission = null,
        public readonly ?string $driveTrain = null,
        public readonly ?string $doors = null,
        public readonly ?int $mileage = null,
        public readonly ?float $value = null,
        public readonly ?float $payoff = null,
        /** @var array<string, mixed> the trade-in as the CRM sent it */
        public readonly array $source = [],
    ) {
    }

    /**
     * DriveCentric nests the vehicle under `vehicle` and keeps the money beside it.
     */
    public static function fromCrm(array $tradeIn): self
    {
        $fields = [
            ...$tradeIn,
            ...(is_array($tradeIn['vehicle'] ?? null) ? $tradeIn['vehicle'] : []),
        ];

        $field = function (string $name) use ($fields): ?string {
            foreach (self::FIELD_ALIASES[$name] as $alias) {
                $value = is_scalar($fields[$alias] ?? null) ? Str::trimToNull((string) $fields[$alias]) : null;

                if ($value !== null) {
                    return $value;
                }
            }

            return null;
        };
        $number = function (string $name) use ($field): ?float {
            $value = str_replace([',', '$'], '', (string) $field($name));

            return is_numeric($value) ? max(0.0, (float) $value) : null;
        };
        $mileage = $number('mileage');

        return new self(
            vin: $field('vin'),
            year: (int) $field('year'),
            make: $field('make'),
            model: $field('model'),
            trim: $field('trim'),
            exteriorColor: $field('exteriorColor'),
            interiorColor: $field('interiorColor'),
            bodyStyle: $field('bodyStyle'),
            engineName: $field('engineName'),
            transmission: $field('transmission'),
            driveTrain: $field('driveTrain'),
            doors: $field('doors'),
            mileage: $mileage !== null ? (int) $mileage : null,
            value: $number('value'),
            payoff: $number('payOff'),
            source: $tradeIn,
        );
    }

    /**
     * A CRM keeps trade-in rows with no vehicle in them; the money or mileage alone is not one.
     */
    public function isEmpty(): bool
    {
        return $this->vin === null
            && $this->year <= 0
            && $this->make === null
            && $this->model === null
            && $this->trim === null;
    }

    /**
     * The CRM's own keys stay (DriveCentric reads back `_vehicle_crm_id` and its nested `vehicle`),
     * with the shared ones on top.
     */
    public function toCustomField(): array
    {
        return [
            ...$this->source,
            'vin' => $this->vin,
            'year' => $this->year > 0 ? $this->year : null,
            'make' => $this->make,
            'model' => $this->model,
            'trim' => $this->trim,
            'exteriorColor' => $this->exteriorColor,
            'interiorColor' => $this->interiorColor,
            'bodyStyle' => $this->bodyStyle,
            'engineName' => $this->engineName,
            'transmission' => $this->transmission,
            'driveTrain' => $this->driveTrain,
            'doors' => $this->doors,
            'mileage' => $this->mileage,
            'value' => $this->value,
            'payOff' => $this->payoff,
        ];
    }
}
