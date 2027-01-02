<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Support;

use Baka\Support\Str;

/**
 * The vehicles of a lead's original payload, as VinSolutions parsed it, under the keys its API uses.
 */
final readonly class PayloadVehicles
{
    // A payload its LeadZilla read has numbers; one sent as JSON has words.
    private const array WANTED = ['0', '1', 'buy', 'lease'];
    private const array TRADE_IN = ['3', 'trade-in', 'tradein'];
    private const array CONDITIONS = ['1' => 'New', '2' => 'Used', 'new' => 'New', 'used' => 'Used'];

    public function __construct(private array $payload)
    {
    }

    public function wanted(): ?array
    {
        return $this->first(self::WANTED);
    }

    public function tradeIn(): ?array
    {
        return $this->first(self::TRADE_IN);
    }

    private function first(array $interests): ?array
    {
        foreach ($this->payload['Vehicles'] ?? [] as $vehicle) {
            if (is_array($vehicle)
                && in_array(strtolower((string) ($vehicle['Interest'] ?? '')), $interests, true)
                && (! empty($vehicle['Model']) || ! empty($vehicle['Vin']))
            ) {
                return $this->map($vehicle);
            }
        }

        return null;
    }

    private function map(array $vehicle): array
    {
        $color = $vehicle['Color'][0] ?? [];
        $fields = [
            'vin' => $vehicle['Vin'] ?? null,
            'dealerStockNum' => $vehicle['StockNumber'] ?? null,
            'year' => $vehicle['Year'] ?? null,
            'make' => $vehicle['Make'] ?? null,
            'model' => $vehicle['Model'] ?? null,
            'trim' => $vehicle['Trim'] ?? null,
            'mileage' => $vehicle['Odometer']['Value'] ?? null,
            'inventoryType' => self::CONDITIONS[strtolower((string) ($vehicle['Status'] ?? ''))] ?? 'Unknown',
            'exteriorColor' => $color['Exterior'] ?? null,
            'interiorColor' => $color['Interior'] ?? null,
            'transmission' => $vehicle['Transmission'] ?? null,
            'engineName' => $vehicle['Engine'] ?? null,
            'driveTrain' => $vehicle['DriveTrain'] ?? null,
            'bodyStyle' => $vehicle['BodyStyle'] ?? null,
            'doors' => $vehicle['Doors'] ?? null,
        ];

        return array_filter(
            $fields,
            fn (mixed $value): bool => is_scalar($value) && Str::trimToNull((string) $value) !== null
        );
    }
}
