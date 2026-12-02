<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\DataTransferObject;

use Kanvas\Guild\Leads\Models\Lead;

final class HubSpotContact
{
    /** @return array<string, mixed> */
    public static function fromLead(Lead $lead): array
    {
        $people = $lead->people;
        $properties = array_filter([
            'firstname' => $people?->firstname,
            'lastname' => $people?->lastname,
            'email' => $lead->email ?: $people?->getEmails()->first()?->value,
            'phone' => $lead->phone ?: $people?->getPhones()->first()?->value,
            'company' => $lead->organization?->name,
            'description' => $lead->description,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        return ['properties' => $properties];
    }
}
