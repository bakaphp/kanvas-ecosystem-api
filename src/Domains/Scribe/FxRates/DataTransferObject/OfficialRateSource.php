<?php

declare(strict_types=1);

namespace Kanvas\Scribe\FxRates\DataTransferObject;

/**
 * Where a country's official exchange rate comes from: the central bank that publishes it (the provider's bank
 * code, e.g. `bcrd`), the local currency the rate is quoted in, and which of the bank's rates documents convert at.
 * Declared by each fiscal regime. Documents convert at the sell rate unless a regime names another one.
 */
final class OfficialRateSource
{
    public const string DEFAULT_RATE_TYPE = 'sell';

    public function __construct(
        public readonly string $bank,
        public readonly string $localCurrency,
        public readonly string $type = self::DEFAULT_RATE_TYPE,
    ) {
    }

    /**
     * Stored in `fx_rates.source`, so a rate always says which bank published it.
     */
    public function sourceLabel(): string
    {
        return 'central_bank:' . $this->bank;
    }
}
