<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\FreeShipping\DataTransferObject;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Illuminate\Support\Carbon;
use Kanvas\Souk\Shipping\FreeShipping\Enums\FreeShippingMixedCartEnum;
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
        public readonly array $services = [FreeShippingRuleEvaluator::CHEAPEST_SERVICE],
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
            services: $data['services'] ?? [FreeShippingRuleEvaluator::CHEAPEST_SERVICE],
            startsAt: self::dateFrom($data['starts_at'] ?? null, $company),
            endsAt: self::dateFrom($data['ends_at'] ?? null, $company),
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
                ? self::dateFrom($data['starts_at'], $company)
                : $rule->starts_at,
            endsAt: array_key_exists('ends_at', $data)
                ? self::dateFrom($data['ends_at'], $company)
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
        $services = [];

        foreach ($this->services as $service) {
            $service = self::canonicalService($service);
            $services[strtolower($service)] ??= $service;
        }

        return array_values($services);
    }

    private static function canonicalService(string $service): string
    {
        $service = trim($service);

        if (strcasecmp($service, FreeShippingRuleEvaluator::CHEAPEST_SERVICE) === 0) {
            return FreeShippingRuleEvaluator::CHEAPEST_SERVICE;
        }

        [$provider, $code] = array_pad(explode(':', $service, 2), 2, '');

        return strtolower($provider) . ':' . $code;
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

    private static function dateFrom(mixed $value, CompanyInterface $company): ?Carbon
    {
        if ($value === null) {
            return null;
        }

        return Carbon::parse($value)->shiftTimezone($company->getTimezoneOrUtc())->utc();
    }

    private static function conditionsFrom(array $conditions): array
    {
        return array_map(
            fn (array $condition): FreeShippingCondition => FreeShippingCondition::fromInput($condition),
            $conditions
        );
    }
}
