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
                : OverwrittenVehicleVerdictEnum::RESTORE;
        }

        return str_ends_with($this->slug, '_') && $this->tagAttributeId !== null
            ? OverwrittenVehicleVerdictEnum::CLEAR
            : OverwrittenVehicleVerdictEnum::OK;
    }

    public function isWrong(): bool
    {
        $verdict = $this->verdict();

        return $verdict === OverwrittenVehicleVerdictEnum::RESTORE || $verdict === OverwrittenVehicleVerdictEnum::CLEAR;
    }

    public function rechargedOtherTag(): bool
    {
        return $this->isWrong() && $this->ownerPaidRechargesWithOtherTag > 0;
    }
}
