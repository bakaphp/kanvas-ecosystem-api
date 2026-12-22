<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\DataTransferObject;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTier as ShippingTierModel;
use Kanvas\Users\Models\Users;
use Spatie\LaravelData\Data;

class ShippingTier extends Data
{
    public function __construct(
        public readonly AppInterface $app,
        public readonly CompanyInterface $company,
        public readonly Users $user,
        public readonly string $code,
        public readonly string $name,
        public readonly int $position = 0,
        public readonly bool $isActive = true,
    ) {
    }

    public static function fromMultiple(
        AppInterface $app,
        Users $user,
        CompanyInterface $company,
        array $data,
    ): self {
        return new self(
            app: $app,
            company: $company,
            user: $user,
            code: strtolower(trim((string) $data['code'])),
            name: trim((string) $data['name']),
            position: (int) ($data['position'] ?? 0),
            isActive: (bool) ($data['is_active'] ?? true),
        );
    }

    public static function forUpdate(
        ShippingTierModel $tier,
        AppInterface $app,
        CompanyInterface $company,
        Users $user,
        array $data,
    ): self {
        return new self(
            app: $app,
            company: $company,
            user: $user,
            code: strtolower(trim((string) ($data['code'] ?? $tier->code))),
            name: trim((string) ($data['name'] ?? $tier->name)),
            position: (int) ($data['position'] ?? $tier->position),
            isActive: (bool) ($data['is_active'] ?? $tier->is_active),
        );
    }
}
