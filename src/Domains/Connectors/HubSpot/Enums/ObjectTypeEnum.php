<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Enums;

/**
 * HubSpot object type ids. Contacts, companies and deals send classic events (`deal.creation`);
 * activities only send generic ones (`object.creation` with an `objectTypeId`).
 */
enum ObjectTypeEnum: string
{
    case CONTACT = '0-1';
    case COMPANY = '0-2';
    case DEAL = '0-3';
    case TASK = '0-27';
    case NOTE = '0-46';
    case MEETING = '0-47';
    case CALL = '0-48';
    case EMAIL = '0-49';

    /**
     * The path segment of the CRM objects API.
     */
    public function apiName(): string
    {
        return match ($this) {
            self::CONTACT => 'contacts',
            self::COMPANY => 'companies',
            self::DEAL => 'deals',
            self::TASK => 'tasks',
            self::NOTE => 'notes',
            self::MEETING => 'meetings',
            self::CALL => 'calls',
            self::EMAIL => 'emails',
        };
    }

    public function isActivity(): bool
    {
        return ! in_array($this, [self::CONTACT, self::COMPANY, self::DEAL], true);
    }

    /**
     * @return list<self>
     */
    public static function activities(): array
    {
        return array_values(array_filter(self::cases(), fn (self $type): bool => $type->isActivity()));
    }

    /**
     * From an event: `objectTypeId` on generic events, the subscription's prefix on classic ones.
     *
     * @param array<string, mixed> $event
     */
    public static function fromEvent(array $event): ?self
    {
        if (isset($event['objectTypeId'])) {
            return self::tryFrom((string) $event['objectTypeId']);
        }

        return match (strtolower(strstr((string) ($event['subscriptionType'] ?? ''), '.', true) ?: '')) {
            'contact' => self::CONTACT,
            'company' => self::COMPANY,
            'deal' => self::DEAL,
            default => null,
        };
    }
}
