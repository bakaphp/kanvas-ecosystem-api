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
    public function __construct(
        public ?int $peopleId = null,
        public ?int $organizationId = null,
        public ?int $leadId = null,
        public ?int $campaignId = null,
        public ?int $userId = null,
        public ?ChannelTypeEnum $channel = null,
        public bool $campaignsOnly = false
    ) {
    }

    /**
     * @param array<string, mixed> $args
     */
    public static function fromArgs(array $args): self
    {
        $id = static fn (string $key): ?int => isset($args[$key]) && $args[$key] !== '' ? (int) $args[$key] : null;

        return new self(
            peopleId: $id('people_id'),
            organizationId: $id('organization_id'),
            leadId: $id('lead_id'),
            campaignId: $id('campaign_id'),
            userId: $id('users_id'),
            channel: self::channel($args['channel'] ?? null),
            campaignsOnly: (bool) ($args['campaigns_only'] ?? false)
        );
    }

    public function narrowsRequests(): bool
    {
        return $this->peopleId !== null
            || $this->organizationId !== null
            || $this->leadId !== null
            || $this->campaignId !== null
            || $this->userId !== null
            || $this->campaignsOnly;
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
