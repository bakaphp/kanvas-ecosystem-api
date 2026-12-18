<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\FreeShipping\DataTransferObject;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Illuminate\Support\Carbon;
use Kanvas\Souk\Shipping\DataTransferObject\FreeShippingRule as FreeShippingEvaluator;
use Kanvas\Souk\Shipping\Enums\FreeShippingMixedCartEnum;
use Kanvas\Souk\Shipping\FreeShipping\Models\FreeShippingRule as FreeShippingRuleModel;
use Kanvas\Users\Models\Users;
use Spatie\LaravelData\Data;

class FreeShippingRule extends Data
{
    public function __construct(
        public readonly AppInterface $app,
        public readonly CompanyInterface $company,
        public readonly Users $user,
        public readonly string $name,
        public readonly bool $isActive = true,
        public readonly FreeShippingMixedCartEnum $mixedCart = FreeShippingMixedCartEnum::ALL_OR_NOTHING,
        public readonly array $services = [FreeShippingEvaluator::CHEAPEST_SERVICE],
        public readonly ?Carbon $startsAt = null,
        public readonly ?Carbon $endsAt = null,
        public readonly ?array $conditions = null,
        public readonly array $sent = [],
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
            name: (string) $data['name'],
            isActive: (bool) ($data['is_active'] ?? true),
            mixedCart: FreeShippingMixedCartEnum::from((string) ($data['mixed_cart'] ?? 'all_or_nothing')),
            services: $data['services'] ?? [FreeShippingEvaluator::CHEAPEST_SERVICE],
            startsAt: isset($data['starts_at']) ? Carbon::parse($data['starts_at']) : null,
            endsAt: isset($data['ends_at']) ? Carbon::parse($data['ends_at']) : null,
            conditions: self::conditionsFrom($data['conditions'] ?? []),
        );
    }

    public static function forUpdate(
        FreeShippingRuleModel $rule,
        AppInterface $app,
        CompanyInterface $company,
        Users $user,
        array $data,
    ): self {
        return new self(
            app: $app,
            company: $company,
            user: $user,
            name: (string) ($data['name'] ?? $rule->name),
            isActive: (bool) ($data['is_active'] ?? $rule->is_active),
            mixedCart: FreeShippingMixedCartEnum::from((string) ($data['mixed_cart'] ?? $rule->mixed_cart)),
            services: $data['services'] ?? $rule->services,
            startsAt: array_key_exists('starts_at', $data)
                ? self::dateFrom($data['starts_at'])
                : $rule->starts_at,
            endsAt: array_key_exists('ends_at', $data)
                ? self::dateFrom($data['ends_at'])
                : $rule->ends_at,
            conditions: isset($data['conditions']) ? self::conditionsFrom($data['conditions']) : null,
            sent: self::sentFields($data),
        );
    }

    public function mergedOnto(FreeShippingRuleModel $locked): self
    {
        $sent = fn (string $field): bool => in_array($field, $this->sent, true);

        return new self(
            app: $this->app,
            company: $this->company,
            user: $this->user,
            name: $sent('name') ? $this->name : $locked->name,
            isActive: $sent('is_active') ? $this->isActive : (bool) $locked->is_active,
            mixedCart: $sent('mixed_cart') ? $this->mixedCart : FreeShippingMixedCartEnum::from($locked->mixed_cart),
            services: $sent('services') ? $this->services : $locked->services,
            startsAt: $sent('starts_at') ? $this->startsAt : $locked->starts_at,
            endsAt: $sent('ends_at') ? $this->endsAt : $locked->ends_at,
            conditions: $this->conditions,
            sent: $this->sent,
        );
    }

    public function normalizedServices(): array
    {
        return array_values(array_unique(array_map(
            fn (string $service): string => strtolower(trim($service)),
            $this->services
        )));
    }

    private static function sentFields(array $data): array
    {
        $clearable = ['starts_at', 'ends_at'];

        return array_keys(array_filter(
            $data,
            fn (mixed $value, string $field): bool => $value !== null || in_array($field, $clearable, true),
            ARRAY_FILTER_USE_BOTH
        ));
    }

    private static function dateFrom(mixed $value): ?Carbon
    {
        return $value === null ? null : Carbon::parse($value);
    }

    private static function conditionsFrom(array $conditions): array
    {
        return array_map(
            fn (array $condition): FreeShippingCondition => FreeShippingCondition::fromInput($condition),
            $conditions
        );
    }
}
