<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Support;

use Kanvas\Guild\Campaigns\Enums\AudienceSkipReasonEnum;

final readonly class AudienceMember
{
    public function __construct(
        public int $userId,
        public ?string $email,
        public ?string $firstName,
        public ?AudienceSkipReasonEnum $skipReason,
    ) {
    }

    public function isEligible(): bool
    {
        return $this->skipReason === null;
    }
}
