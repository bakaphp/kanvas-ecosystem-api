<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\LinkedFields\Fields;

use Baka\Support\Str;
use Kanvas\Connectors\SalesAssist\Enums\LeadCustomFieldEnum;
use Kanvas\Inventory\Products\Models\Products;

/**
 * The vehicle of interest fills both the vehicle-info and the sold-vehicle fields.
 */
class VehicleFields extends FieldSection
{
    public function fields(): array
    {
        $vehicle = $this->vehicle();
        $year = $this->translated($vehicle['year']);
        $make = $this->translated($vehicle['make']);
        $model = $this->translated($vehicle['model']);
        $condition = ! empty($vehicle['condition']) ? ucfirst(strtolower((string) $vehicle['condition'])) : null;
        $prefillOdometer = $this->source->prefillValue('lead.sold-vehicle.odometer');

        return [
            'lead.vehicle-info.stk_number' => $vehicle['stk_number'],
            'lead.vehicle-info.condition' => $condition,
            'lead.vehicle-info.year' => $year,
            'lead.vehicle-info.make' => $make,
            'lead.vehicle-info.model' => $model,
            'lead.vehicle-info.serial_no' => '',
            'lead.vehicle-info.vin' => $vehicle['vin'],
            'lead.vehicle-info.odometer' => $this->filledOrNull($vehicle['mileage']),
            'lead.vehicle-info.vin_last_8' => $this->vinLastEight($vehicle['vin']),
            'lead.sold-vehicle.stk_number' => $this->filledOrNull($vehicle['stk_number']),
            'lead.sold-vehicle.condition' => $condition,
            'lead.sold-vehicle.year' => $this->filledOrNull($year),
            'lead.sold-vehicle.make' => $this->filledOrNull($make),
            'lead.sold-vehicle.model' => $this->filledOrNull($model),
            'lead.sold-vehicle.vin' => $this->filledOrNull($vehicle['vin']),
            'lead.sold-vehicle.trim' => $vehicle['trim'],
            'lead.sold-vehicle.cylinders' => $vehicle['engine_size'],
            'lead.sold-vehicle.body_type' => $vehicle['body_style'],
            'lead.sold-vehicle.ext_color' => $vehicle['ext_color'],
            'lead.sold-vehicle.odometer' => ! empty($prefillOdometer) ? $prefillOdometer : $vehicle['mileage'],
            'lead.sold-vehicle.vin_last_8' => $this->vinLastEight($vehicle['vin']),
        ];
    }

    /**
     * The stored vehicle of interest, with VinSolutions' `autoEntity` and the dealer's inventory filling
     * what it leaves out, and the PDF editor's values after that.
     */
    private function vehicle(): array
    {
        $vehicle = $this->source->arrayField(LeadCustomFieldEnum::VEHICLE_OF_INTEREST->value);
        $inventory = is_array($vehicle['autoEntity'] ?? null) ? $vehicle['autoEntity'] : [];

        if (isset($vehicle['isNew'])) {
            $condition = (bool) $vehicle['isNew'] ? 'New' : 'Used';
        } else {
            $condition = $vehicle['inventoryType'] ?? $this->source->pdf('lead.vehicle-info.condition') ?? '';
        }

        if (empty($vehicle['year']) && ! empty($vehicle['yearFrom'])) {
            $vehicle['year'] = $vehicle['yearFrom'];
        }

        $product = ! empty($vehicle['vin']) ? $this->product((string) $vehicle['vin']) : null;
        $incomplete = empty($vehicle['model'])
            || empty($vehicle['year'])
            || strtolower((string) $condition) === 'unknown';

        if ($product !== null && $incomplete) {
            $vehicle['model'] = $product->getAttributeByName('model')?->value;
            $vehicle['year'] = $product->getAttributeByName('year')?->value;
            $condition = (int) $product->getAttributeByName('new')?->value === 1 ? 'New' : 'Used';
        }

        foreach (['year', 'make', 'model', 'vin', 'trim', 'dealerStockNum'] as $field) {
            if (empty($vehicle[$field]) && isset($inventory[$field])) {
                $vehicle[$field] = $inventory[$field];
            }
        }

        $mileage = $inventory['mileage'] ?? $vehicle['mileage'] ?? 0;

        return [
            'stk_number' => $vehicle['stockNumber']
                ?? $this->source->pdf('lead.vehicle-info.stk_number')
                ?? $vehicle['dealerStockNum']
                ?? '',
            'condition' => $condition,
            'year' => $this->filledOrNull($vehicle['year'] ?? null)
                ?? $this->source->pdf('lead.vehicle-info.year')
                ?? '',
            'make' => $vehicle['make'] ?? $this->source->pdf('lead.vehicle-info.make') ?? '',
            'model' => $vehicle['model'] ?? $this->source->pdf('lead.vehicle-info.model') ?? '',
            'vin' => $vehicle['vin'] ?? $this->source->pdf('lead.vehicle-info.vin') ?? '',
            'trim' => $vehicle['trim'] ?? $this->source->pdf('lead.vehicle-info.trim') ?? '',
            'mileage' => (int) str_replace(',', '', (string) $mileage) === 0 ? 0 : $this->mileage($mileage),
            'engine_size' => $vehicle['engineName'] ?? $inventory['engineName'] ?? '',
            'body_style' => $vehicle['bodyStyle'] ?? $inventory['decodeD_BodyStyle'] ?? '',
            'ext_color' => $vehicle['exteriorColor'] ?? '',
        ];
    }

    private function product(string $vin): ?Products
    {
        $lead = $this->source->lead;

        return Products::query()
            ->where('slug', $vin)
            ->fromApp($lead->app)
            ->fromCompany($lead->company)
            ->notDeleted()
            ->first();
    }

    /**
     * Inventory names come as translation JSON (`{"en": "Camry"}`).
     */
    private function translated(mixed $value): mixed
    {
        if (! is_string($value) || ! Str::isJson($value)) {
            return $value;
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? ($decoded['en'] ?? $value) : $value;
    }
}
