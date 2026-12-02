<?php

declare(strict_types=1);

namespace App\GraphQL\Scribe\Mutations\SalesOrders;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Scribe\PdfIngest\Models\PdfIngestLog;
use Kanvas\Scribe\SalesOrders\Intake\Actions\DismissWaitingCustomerPoAction;

class CustomerPoInboxMutation
{
    use ResolvesActingContext;

    public function dismiss(mixed $rootValue, array $request): PdfIngestLog
    {
        $ctx = $this->actingContext();

        return new DismissWaitingCustomerPoAction(
            PdfIngestLog::getWaitingCustomerPo($ctx->app, $ctx->company, (int) $request['id']),
            $ctx->user,
            $request['reason'] ?? null,
        )->execute();
    }
}
