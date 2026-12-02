<?php

declare(strict_types=1);

namespace App\GraphQL\Scribe\Queries\Quotes;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Scribe\Quotes\Services\QuoteStatusTotalsService;

class QuoteStatusQuery
{
    use ResolvesActingContext;

    /**
     * @return list<array{status: string, currency: string, count: int, total: string}>
     */
    public function totals(mixed $rootValue, array $request): array
    {
        $ctx = $this->actingContext();

        return new QuoteStatusTotalsService()->summarize($ctx->app, $ctx->company);
    }
}
