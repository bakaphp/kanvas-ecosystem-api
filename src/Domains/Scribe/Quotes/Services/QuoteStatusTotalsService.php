<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Quotes\Services;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Kanvas\Scribe\Quotes\Enums\QuoteStatusEnum;
use Kanvas\Scribe\Quotes\Models\Quote;
use Kanvas\Scribe\Support\Services\DocumentStatusTotalsService;

/**
 * How many quotes sit at each status and what they add up to, for the tabs above the quotes list
 * (DocumentStatusTotalsService). A superseded quote is counted under its own status: its revision carries on.
 */
class QuoteStatusTotalsService
{
    /**
     * @return list<array{status: string, currency: string, count: int, total: string}>
     */
    public function summarize(AppInterface $app, CompanyInterface $company): array
    {
        // Ids, not the models: a company model is widened to every company under an app key.
        return new DocumentStatusTotalsService()->summarize(
            Quote::query()->fromApp($app->getId())->fromCompany($company->getId())->notDeleted(),
            'status',
            'total_native',
            array_column(QuoteStatusEnum::cases(), 'value')
        );
    }
}
