<?php

declare(strict_types=1);

namespace Kanvas\Communication\Reports\DataTransferObject;

use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Exceptions\ValidationException;

/**
 * Whose sends a report covers. Every key is one the send recorded when it was filed, so a filter never
 * reaches across to the crm database.
 */
final readonly class ReportFilter
{
    public const array SENDER_TYPES = ['agent', 'user'];

    /**
     * @param class-string|null $entityType a model from `communication.report_entities`
     */
    public function __construct(
        public ?int $peopleId = null,
        public ?int $organizationId = null,
        public ?int $leadId = null,
        public ?int $campaignId = null,
        public ?int $userId = null,
        public ?ChannelTypeEnum $channel = null,
        public bool $campaignsOnly = false,
        public ?string $entityType = null,
        public ?int $entityId = null,
        public ?string $senderType = null
    ) {
    }

    /**
     * @param array<string, mixed> $args
     */
    public static function fromArgs(array $args): self
    {
        $id = static fn (string $key): ?int => isset($args[$key]) && $args[$key] !== '' ? (int) $args[$key] : null;
        $entityType = self::entityType($args['entity_type'] ?? null);

        if (($entityType === null) !== ($id('entity_id') === null)) {
            throw new ValidationException('entity_type and entity_id go together.');
        }

        return new self(
            peopleId: $id('people_id'),
            organizationId: $id('organization_id'),
            leadId: $id('lead_id'),
            campaignId: $id('campaign_id'),
            userId: $id('users_id'),
            channel: self::channel($args['channel'] ?? null),
            campaignsOnly: (bool) ($args['campaigns_only'] ?? false),
            entityType: $entityType,
            entityId: $id('entity_id'),
            senderType: self::senderType($args['sender_type'] ?? null)
        );
    }

    /**
     * Only these sends, whatever teammate the caller asked about.
     */
    public function onlySentBy(int $userId): self
    {
        return new self(
            peopleId: $this->peopleId,
            organizationId: $this->organizationId,
            leadId: $this->leadId,
            campaignId: $this->campaignId,
            userId: $userId,
            channel: $this->channel,
            campaignsOnly: $this->campaignsOnly,
            entityType: $this->entityType,
            entityId: $this->entityId,
            senderType: $this->senderType
        );
    }

    public function narrowsRequests(): bool
    {
        return ! $this->readsFromTotals() || $this->campaignId !== null || $this->campaignsOnly;
    }

    /**
     * The daily totals are kept per channel and campaign only.
     */
    public function readsFromTotals(): bool
    {
        return $this->peopleId === null
            && $this->organizationId === null
            && $this->leadId === null
            && $this->userId === null
            && $this->entityId === null
            && $this->senderType === null;
    }

    /**
     * The API names a record by a short key (`invoice`), never by a class a caller could pick freely.
     *
     * @return class-string|null
     */
    public static function entityType(mixed $key): ?string
    {
        if ($key === null || $key === '') {
            return null;
        }

        return config('communication.report_entities')[(string) $key]
            ?? throw new ValidationException('Unknown entity_type ' . $key . '.');
    }

    public static function entityKey(?string $class): ?string
    {
        if ($class === null) {
            return null;
        }

        $key = array_search($class, config('communication.report_entities'), true);

        return $key === false ? null : (string) $key;
    }

    /**
     * The sender a request recorded (`Sender::forAgent()` / `forUser()`): the AI or a teammate.
     */
    private static function senderType(mixed $type): ?string
    {
        if ($type === null || $type === '') {
            return null;
        }

        return in_array($type, self::SENDER_TYPES, true)
            ? (string) $type
            : throw new ValidationException('Unknown sender_type ' . $type . '. Use agent or user.');
    }

    private static function channel(mixed $channel): ?ChannelTypeEnum
    {
        if ($channel === null || $channel === '') {
            return null;
        }

        return ChannelTypeEnum::tryFrom((string) $channel)
            ?? throw new ValidationException('Unknown channel ' . $channel . '.');
    }
}
