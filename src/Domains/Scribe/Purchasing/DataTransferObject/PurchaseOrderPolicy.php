<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Purchasing\DataTransferObject;

use Kanvas\Companies\Models\Companies;
use Kanvas\Scribe\Purchasing\Enums\PurchaseOrderConfigurationEnum;

/**
 * How a company buys: the rules its purchase orders follow. Stored on the company as `scribe_purchase_order_policy`;
 * a company that never set it runs on the defaults, and a tolerance missing from it falls back to the standalone
 * setting the company used before the policy existed.
 */
final class PurchaseOrderPolicy
{
    public const string SETTING = 'scribe_purchase_order_policy';

    public function __construct(
        public readonly float $overReceiptTolerancePercent = 0.0,
        public readonly float $priceTolerancePercent = 0.0,
    ) {
    }

    public static function forCompany(Companies $company): self
    {
        $stored = $company->get(self::SETTING);

        return self::fromArray(is_array($stored) ? $stored : [], $company);
    }

    /**
     * @param array<string, mixed> $raw
     */
    public static function fromArray(array $raw, ?Companies $company = null): self
    {
        return new self(
            overReceiptTolerancePercent: self::percent(
                $raw,
                'over_receipt_tolerance_percent',
                $company?->get(PurchaseOrderConfigurationEnum::OVER_RECEIPT_TOLERANCE_PERCENT->value)
            ),
            priceTolerancePercent: self::percent(
                $raw,
                'price_tolerance_percent',
                $company?->get(PurchaseOrderConfigurationEnum::PRICE_TOLERANCE_PERCENT->value)
            ),
        );
    }

    /**
     * @return array<string, float>
     */
    public function toArray(): array
    {
        return [
            'over_receipt_tolerance_percent' => $this->overReceiptTolerancePercent,
            'price_tolerance_percent' => $this->priceTolerancePercent,
        ];
    }

    /**
     * @param array<string, mixed> $raw
     */
    private static function percent(array $raw, string $key, mixed $legacy): float
    {
        $value = $raw[$key] ?? $legacy;

        return is_numeric($value) ? (float) $value : 0.0;
    }
}
