<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Mapping;

/**
 * HubSpot company → Organization. An organization keeps its address as one line, so HubSpot's address
 * parts are joined into it.
 */
final class CompanyProperties
{
    public const array NAMES = ['name', 'domain', 'phone', 'address', 'city', 'state', 'zip', 'country'];

    public const array ADDRESS = ['address', 'city', 'state', 'zip', 'country'];

    /**
     * @param array<string, mixed> $properties
     * @return array<string, string>
     */
    public static function from(array $properties): array
    {
        $values = [];

        foreach (self::NAMES as $name) {
            $values[$name] = trim((string) ($properties[$name] ?? ''));
        }

        return $values;
    }

    /**
     * @param array<string, string> $values
     */
    public static function addressLine(array $values): string
    {
        $cityLine = trim(implode(' ', array_filter([
            implode(', ', array_filter([$values['city'], $values['state']])),
            $values['zip'],
        ])));

        return implode(', ', array_filter([$values['address'], $cityLine, $values['country']]));
    }
}
