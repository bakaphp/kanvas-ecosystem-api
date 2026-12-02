<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Services;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Illuminate\Database\Eloquent\Builder;
use Kanvas\Scribe\SalesOrders\Enums\SalesOrderStatusEnum;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Kanvas\Scribe\Support\Services\DocumentStatusTotalsService;

/**
 * How many sales orders sit at each stage and what they add up to, for the totals above a list
 * (DocumentStatusTotalsService).
 */
class SalesOrderStageSummaryService
{
    /**
     * @param bool $orderFlowOnly only the orders that become an order when confirmed: a PO read by the intake, or
     *                            a quote the customer accepted
     *
     * @return list<array{document_status: string, currency: string, count: int, total: string}>
     */
    public function summarize(AppInterface $app, CompanyInterface $company, bool $orderFlowOnly = false): array
    {
        // Ids, not the models: an id is what both scopes take literally (a company model is widened to every
        // company under an app key), and a total must never cross tenants.
        $orders = SalesOrder::query()
            ->fromApp($app->getId())
            ->fromCompany($company->getId())
            ->notDeleted()
            ->when($orderFlowOnly, static fn (Builder $orders) => $orders->fromIntakeOrQuote());

        return array_map(
            static fn (array $stage): array => [
                'document_status' => $stage['status'],
                'currency' => $stage['currency'],
                'count' => $stage['count'],
                'total' => $stage['total'],
            ],
            new DocumentStatusTotalsService()->summarize(
                $orders,
                'document_status',
                'order_total',
                array_column(SalesOrderStatusEnum::cases(), 'value')
            )
        );
    }
}
