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

    protected function date(mixed $value): ?DateTimeInterface
    {
        return $value instanceof DateTimeInterface ? $value : DateHelper::parseStrict($value);
    }

    protected function formatDate(mixed $value, string $format): ?string
    {
        return $this->date($value)?->format($format);
    }

    protected function miles(mixed $value): int
    {
        return is_scalar($value) ? (int) str_replace(',', '', (string) $value) : 0;
    }

    protected function mileage(mixed $value): string
    {
        return Number::format($this->miles($value));
    }

    protected function arrayAt(array $data, string $key): array
    {
        return is_array($data[$key] ?? null) ? $data[$key] : [];
    }

    protected function vinLastEight(mixed $vin): ?string
    {
        return ! empty($vin) ? substr((string) $vin, -8) : null;
    }
}
