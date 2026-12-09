<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\Actions;

use Kanvas\Connectors\SalesAssist\DataTransferObject\LeadVehicleOfInterest;
use Kanvas\Connectors\SalesAssist\Enums\LeadCustomFieldEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\SystemModules\Models\SystemModules;
use Spatie\Activitylog\Models\Activity;

/**
 * Sign Docs prefills its vehicle from the `prefill-sign-docs` custom field, a snapshot the client wrote
 * through `createActivityLog` (often at credit-app time), so a later vehicle of interest change never
 * reaches it. This rebuilds only the vehicle keys from the current vehicle of interest when their VIN
 * differs; buyer, insurance, address and every other key stay as they are.
 *
 * `createActivityLog` merges the lead's previous activity properties back into the prefill on every
 * call, so the activity rows carry the same keys and are rewritten too, or the old vehicle comes back.
 */
class SyncSignDocsVehicleAction
{
    protected const array GROUPS = ['lead.sold-vehicle.', 'lead.vehicle-info.'];

    public function __construct(
        protected readonly Lead $lead,
    ) {
    }

    /**
     * @return array{from: string, to: string, activities: int}|null the VIN change, null when nothing was stale
     */
    public function execute(bool $dryRun = false): ?array
    {
        $stored = $this->lead->get(LeadCustomFieldEnum::VEHICLE_OF_INTEREST->value);
        $vehicle = LeadVehicleOfInterest::fromCrm(is_array($stored) ? $stored : []);

        if ($vehicle->vin === null) {
            return null;
        }

        $prefill = $this->lead->get(LeadCustomFieldEnum::PREFILL_SIGN_DOCS->value);
        $rewrittenPrefill = is_array($prefill) ? self::rewrite($prefill, $vehicle) : null;

        $activities = Activity::query()
            ->whereIn('subject_type', [Lead::class, SystemModules::getLegacyNamespace(Lead::class)])
            ->where('subject_id', $this->lead->getId())
            ->get()
            ->map(fn (Activity $activity): array => [
                $activity,
                self::rewrite($activity->properties?->toArray() ?? [], $vehicle),
            ])
            ->filter(fn (array $pair): bool => $pair[1] !== null);

        $from = match (true) {
            $rewrittenPrefill !== null => self::staleVin($prefill, $vehicle),
            $activities->isNotEmpty() => self::staleVin(
                $activities->first()[0]->properties->toArray(),
                $vehicle
            ),
            default => null,
        };

        if ($from === null) {
            return null;
        }

        if (! $dryRun) {
            if ($rewrittenPrefill !== null) {
                $this->lead->set(LeadCustomFieldEnum::PREFILL_SIGN_DOCS->value, $rewrittenPrefill);
            }

            foreach ($activities as [$activity, $properties]) {
                $activity->update(['properties' => $properties]);
            }
        }

        return ['from' => $from, 'to' => $vehicle->vin, 'activities' => $activities->count()];
    }

    /**
     * @return array<string, mixed>|null the fields with the vehicle keys rebuilt, null when none is stale
     */
    public static function rewrite(array $fields, LeadVehicleOfInterest $vehicle): ?array
    {
        $stale = array_filter(
            self::GROUPS,
            fn (string $prefix): bool => self::isStale($fields[$prefix . 'vin'] ?? null, $vehicle)
        );

        if ($stale === []) {
            return null;
        }

        $values = [
            'vin' => $vehicle->vin,
            'vin_last_8' => substr((string) $vehicle->vin, -8),
            'year' => $vehicle->year > 0 ? $vehicle->year : '',
            'make' => $vehicle->make ?? '',
            'model' => $vehicle->model ?? '',
            'trim' => $vehicle->trim ?? '',
            'stk_number' => $vehicle->stockNumber ?? '',
            'odometer' => $vehicle->mileage ?? '',
            'condition' => match ($vehicle->isNew) {
                true => 'New',
                false => 'Used',
                null => '',
            },
            // The vehicle of interest has no source for these; the old car's would be wrong on the new VIN.
            'ext_color' => '',
            'body_type' => '',
            'cylinders' => '',
        ];

        foreach ($stale as $prefix) {
            foreach ($values as $key => $value) {
                $fields[$prefix . $key] = $value;
            }
        }

        return $fields;
    }

    protected static function staleVin(array $fields, LeadVehicleOfInterest $vehicle): ?string
    {
        foreach (self::GROUPS as $prefix) {
            if (self::isStale($fields[$prefix . 'vin'] ?? null, $vehicle)) {
                return (string) $fields[$prefix . 'vin'];
            }
        }

        return null;
    }

    /**
     * Only a VIN on both sides says the car changed; an empty one is left alone.
     */
    protected static function isStale(mixed $vin, LeadVehicleOfInterest $vehicle): bool
    {
        $current = is_scalar($vin) ? strtoupper(trim((string) $vin)) : '';
        $wanted = strtoupper(trim((string) $vehicle->vin));

        return $current !== '' && $wanted !== '' && $current !== $wanted;
    }
}
