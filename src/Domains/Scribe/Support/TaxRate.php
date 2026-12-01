<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Support;

use Baka\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Kanvas\Exceptions\ValidationException;

/**
 * The tax a rate gives on a line. Scribe stores a tax rate as a fraction (0.18) or a percent (18) and both
 * mean 18% (EcfDocumentBuilder::percentOf), so the rate is kept as it was given and read the same way here.
 */
final class TaxRate
{
    public static function amountOn(BigDecimal $taxable, float $rate): float
    {
        self::assertValid($rate);
        $fraction = $rate <= 1.0 ? Money::of($rate) : Money::of($rate)->dividedBy(100, 6, RoundingMode::HalfUp);

        return Money::stored($taxable->multipliedBy($fraction));
    }

    public static function assertValid(float $rate): void
    {
        if ($rate < 0 || $rate > 100) {
            throw new ValidationException('A tax rate is between 0 and 100: 18 (or 0.18) for 18%.');
        }
    }

    /**
     * The tax of a line as a person or a screen sent it. An amount that was sent is kept, cent for cent: it may
     * be the amount another system already charged. Only a rate sent with no amount is worked out, on what the
     * line is worth after its discount.
     *
     * Imports build their lines themselves and never come through here, so a document issued elsewhere keeps the
     * tax it was issued with.
     *
     * @param array<string, mixed> $line a line of ScribeInvoiceLineInput / ScribeQuoteLineInput
     */
    public static function ofInputLine(array $line): float
    {
        if (isset($line['tax_amount_native'])) {
            return (float) $line['tax_amount_native'];
        }

        if (! isset($line['tax_rate'])) {
            return 0.0;
        }

        $taxable = Money::of($line['quantity'] ?? 1)
            ->multipliedBy(Money::of($line['unit_price_native']))
            ->minus(Money::of($line['discount_amount_native'] ?? 0));

        return self::amountOn($taxable, (float) $line['tax_rate']);
    }
}
