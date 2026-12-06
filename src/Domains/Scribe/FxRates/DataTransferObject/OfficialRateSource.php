<?php

declare(strict_types=1);

namespace Kanvas\Scribe\FxRates\DataTransferObject;

/**
 * Where a country's official exchange rate comes from: the central bank that publishes it (the provider's bank
 * code, e.g. `bcrd`) and the local currency the rate is quoted in. Declared by each fiscal regime. The rate type is
 * not a regime's choice: every document, in every country, converts at the bank's sell rate.
 */
final class OfficialRateSource
{
    public const string RATE_TYPE = 'sell';

    public function __construct(
        public readonly string $bank,
        public readonly string $localCurrency,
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
