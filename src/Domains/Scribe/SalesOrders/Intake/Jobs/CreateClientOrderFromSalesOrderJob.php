<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kanvas\Apps\Models\Apps;
use Kanvas\Scribe\SalesOrders\Intake\Actions\CreateClientOrderFromSalesOrderAction;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoIntakeNotifier;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Throwable;

/**
 * After confirmation, creates the order and either an ERP quote or a draft invoice. Retries reuse the order;
 * when the tries run out, the owner is told and the quote is marked failed. A try the worker killed (a timeout)
 * never reached the action's own record, so the mark is made here too.
 */
final class CreateClientOrderFromSalesOrderJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public function __construct(
        public readonly Apps $app,
        public readonly SalesOrder $salesOrder,
    ) {
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->app);

        new CreateClientOrderFromSalesOrderAction($this->salesOrder)->execute();
    }

    public function failed(Throwable $exception): void
    {
        $this->overwriteAppService($this->app);

        $action = new CreateClientOrderFromSalesOrderAction($this->salesOrder);

        new CustomerPoIntakeNotifier()->quoteFailed($this->salesOrder, $action->reasonFor($exception));
        $action->recordFailure($exception);
    }
}
