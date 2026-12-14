<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Purchasing\DataTransferObject;

use Baka\Support\Money;
use Baka\Support\Str;
use Brick\Math\RoundingMode;
use Closure;
use Illuminate\Support\Facades\Cache;
use Kanvas\Companies\Models\Companies;
use Kanvas\Scribe\Purchasing\Enums\PurchaseOrderConfigurationEnum;

/**
 * How a company buys: the rules its purchase orders follow. Stored on the company as `scribe_purchase_order_policy`;
 * a company that never set it runs on the defaults, and a tolerance missing from it falls back to the standalone
 * setting the company used before the policy existed. Each approval level adds one approval step for orders that reach its amount.
 */
final class PurchaseOrderPolicy
{
    public const string SETTING = 'scribe_purchase_order_policy';

    /**
     * @param list<array{from_amount: string, role: string|null}> $approvalLevels ascending by from_amount
     */
    public function __construct(
        public readonly float $overReceiptTolerancePercent = 0.0,
        public readonly float $priceTolerancePercent = 0.0,
        public readonly bool $creatorCannotApprove = false,
        public readonly ?string $approvalCurrency = null,
        public readonly array $approvalLevels = [],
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
            creatorCannotApprove: (bool) ($raw['creator_cannot_approve'] ?? false),
            approvalCurrency: Str::trimToNull(strtoupper((string) ($raw['approval_currency'] ?? ''))),
            approvalLevels: self::levels((array) ($raw['approval_levels'] ?? [])),
        );
    }

    /** Runs the work while no other request changes this company's levels or submits an order against them. */
    public static function whileLevelsAreStable(Companies $company, Closure $work): mixed
    {
        return Cache::lock('scribe_po_policy_' . $company->getId(), 15)->block(10, $work);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'over_receipt_tolerance_percent' => $this->overReceiptTolerancePercent,
            'price_tolerance_percent' => $this->priceTolerancePercent,
            'creator_cannot_approve' => $this->creatorCannotApprove,
            'approval_currency' => $this->approvalCurrency,
            'approval_levels' => $this->approvalLevels,
        ];
    }

    /** How many approval levels an order needs; another currency than the levels' needs all of them, the strict side. */
    public function approvalTier(string|int|float $total, string $currency): int
    {
        if ($this->approvalLevels === []) {
            return 0;
        }

        if (strtoupper($currency) !== $this->approvalCurrency) {
            return count($this->approvalLevels);
        }

        return count(array_filter(
            $this->approvalLevels,
            static fn (array $level): bool => Money::of($level['from_amount'])->isLessThanOrEqualTo(Money::of($total))
        ));
    }

    /**
     * @param array<string, mixed> $raw
     */
    private static function percent(array $raw, string $key, mixed $legacy): float
    {
        $value = $raw[$key] ?? $legacy;

        return is_numeric($value) ? (float) $value : 0.0;
    }

    /**
     * @param array<int, mixed> $raw
     *
     * @return list<array{from_amount: string, role: string|null}>
     */
    private static function levels(array $raw): array
    {
        $levels = array_map(
            static fn (mixed $level): array => [
                'from_amount' => self::amount($level['from_amount'] ?? 0),
                'role' => Str::trimToNull((string) ($level['role'] ?? '')),
            ],
            array_filter($raw, 'is_array')
        );

        usort($levels, static fn (array $a, array $b): int => Money::of($a['from_amount'])->compareTo($b['from_amount']));

        return $levels;
    }

    /** A float goes through four fixed decimals: its default string form keeps only 14 digits and would merge close amounts. */
    private static function amount(string|int|float $value): string
    {
        return (string) Money::of(is_float($value) ? sprintf('%.4F', $value) : $value)->toScale(4, RoundingMode::HalfUp);
    }
}
