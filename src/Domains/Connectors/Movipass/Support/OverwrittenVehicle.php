<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Movipass\Support;

use Kanvas\Connectors\Movipass\Enums\OverwrittenVehicleVerdictEnum;

final readonly class OverwrittenVehicle
{
    public function __construct(
        public int $productId,
        public int $variantId,
        public string $slug,
        public int $ownerId,
        public int $writerId,
        public string $overwrittenAt,
        public string $tagSlug,
        public ?int $tagAttributeId,
        public ?string $currentTag,
        public ?string $ownerTag,
        public int $ownerPaidRechargesWithOtherTag,
        public float $ownerPaidAmountWithOtherTag,
        public bool $writerIsStaff,
    ) {
    }

    public function verdict(): OverwrittenVehicleVerdictEnum
    {
        if ($this->writerIsStaff) {
            return OverwrittenVehicleVerdictEnum::STAFF;
        }

        if ($this->ownerTag !== null) {
            return $this->currentTag === $this->ownerTag
                ? OverwrittenVehicleVerdictEnum::OK
                : OverwrittenVehicleVerdictEnum::WRONG;
        }

        return str_ends_with($this->slug, '_') && $this->tagAttributeId !== null
            ? OverwrittenVehicleVerdictEnum::WRONG
            : OverwrittenVehicleVerdictEnum::OK;
    }

    public function isWrong(): bool
    {
        return $this->verdict() === OverwrittenVehicleVerdictEnum::WRONG;
    }

    public function rechargedOtherTag(): bool
    {
        return $this->isWrong() && $this->ownerPaidRechargesWithOtherTag > 0;
    }
}
