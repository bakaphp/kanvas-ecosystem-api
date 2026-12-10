<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\LinkedFields\Fields;

use Baka\Support\DateHelper;
use Baka\Support\Money;
use Baka\Support\Number;
use Brick\Math\BigDecimal;
use DateTimeInterface;
use Kanvas\Connectors\SalesAssist\LinkedFields\LinkedFieldsSource;

/**
 * One group of the e-sign PDF's linked fields. Keys are the PDF's own field names, so they never change.
 */
abstract class FieldSection
{
    public function __construct(
        protected readonly LinkedFieldsSource $source,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    abstract public function fields(): array;

    protected function filledOrNull(mixed $value): mixed
    {
        return ! empty($value) ? $value : null;
    }

    protected function pdfOrNull(string $key): mixed
    {
        return $this->filledOrNull($this->source->pdf($key));
    }

    protected function amount(mixed $value): BigDecimal
    {
        $number = is_scalar($value) ? Number::toFloat((string) $value) : null;

        return Money::of($number ?? 0);
    }

    protected function formatDate(mixed $value, string $format, string $from = 'Y-m-d'): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format($format);
        }

        return DateHelper::isValid($value, $from) ? DateHelper::parseExact($value, $from)->format($format) : null;
    }

    protected function mileage(mixed $value): string
    {
        return Number::format((int) str_replace(',', '', (string) $value));
    }

    protected function vinLastEight(mixed $vin): ?string
    {
        return ! empty($vin) ? substr((string) $vin, -8) : null;
    }
}
