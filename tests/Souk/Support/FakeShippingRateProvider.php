<?php

declare(strict_types=1);

namespace Tests\Souk\Support;

use Kanvas\Souk\Shipping\Contracts\ShippingRateProviderInterface;
use Kanvas\Souk\Shipping\DataTransferObject\ShipmentRequest;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use RuntimeException;

final class FakeShippingRateProvider implements ShippingRateProviderInterface
{
    public static array $quotes = [];

    public static array $calls = [];

    public static array $down = [];

    public function __construct(
        private readonly string $name,
    ) {
    }

    public static function reset(): void
    {
        self::$quotes = [];
        self::$calls = [];
        self::$down = [];
    }

    public function name(): string
    {
        return $this->name;
    }

    public function integration(): ?IntegrationsEnum
    {
        return IntegrationsEnum::YUSEN;
    }

    public function supports(ShipmentRequest $request): bool
    {
        return true;
    }

    public function quote(ShipmentRequest $request): array
    {
        self::$calls[$this->name] = (self::$calls[$this->name] ?? 0) + 1;

        if (in_array($this->name, self::$down, true)) {
            throw new RuntimeException('carrier down');
        }

        return self::$quotes[$this->name] ?? [];
    }
}
