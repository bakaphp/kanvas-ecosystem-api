<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\FreeShipping\Repositories;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Kanvas\Souk\Shipping\FreeShipping\DataTransferObject\FreeShippingRuleEvaluator;
use Kanvas\Souk\Shipping\FreeShipping\Models\FreeShippingRule as FreeShippingRuleModel;

class FreeShippingRulesRepository
{
    private const int CACHE_TTL_SECONDS = 3600;

    public static function forCompany(AppInterface $app, CompanyInterface $company): array
    {
        $now = Carbon::now();

        return array_values(array_map(
            FreeShippingRuleEvaluator::fromSnapshot(...),
            array_filter(
                self::snapshots($app->getId(), $company->getId()),
                fn (array $snapshot): bool => self::isWithinWindow($snapshot, $now)
            )
        ));
    }

    public static function find(AppInterface $app, CompanyInterface $company, int $ruleId): ?FreeShippingRuleEvaluator
    {
        foreach (self::forCompany($app, $company) as $rule) {
            if ($rule->id === $ruleId) {
                return $rule;
            }
        }

        return null;
    }

    public static function forget(int $appId, int $companyId): void
    {
        Cache::forever(self::generationKey($appId, $companyId), (string) Str::uuid());
    }

    private static function snapshots(int $appId, int $companyId): array
    {
        return Cache::remember(
            self::cacheKey($appId, $companyId, self::generation($appId, $companyId)),
            self::CACHE_TTL_SECONDS,
            fn (): array => FreeShippingRuleModel::query()
                ->with('conditions')
                ->fromApp($appId)
                ->fromCompany($companyId)
                ->where('is_active', 1)
                ->orderBy('id')
                ->get()
                ->map(fn (FreeShippingRuleModel $rule): array => $rule->snapshot())
                ->all()
        );
    }

    private static function isWithinWindow(array $snapshot, Carbon $now): bool
    {
        return ($snapshot['starts_at'] === null || Carbon::parse($snapshot['starts_at'])->lessThanOrEqualTo($now))
            && ($snapshot['ends_at'] === null || Carbon::parse($snapshot['ends_at'])->greaterThanOrEqualTo($now));
    }

    private static function generation(int $appId, int $companyId): string
    {
        $key = self::generationKey($appId, $companyId);

        Cache::add($key, (string) Str::uuid());

        return (string) Cache::get($key);
    }

    private static function generationKey(int $appId, int $companyId): string
    {
        return 'free-shipping-rules-generation:' . $appId . ':' . $companyId;
    }

    private static function cacheKey(int $appId, int $companyId, string $generation): string
    {
        return 'free-shipping-rules:' . $appId . ':' . $companyId . ':' . $generation;
    }
}
