<?php

declare(strict_types=1);

namespace App\GraphQL\Souk\Queries\Payments;

use App\GraphQL\Concerns\ResolvesActingContext;
use Illuminate\Support\Carbon;
use Kanvas\Souk\Orders\Models\OrderTypes;
use Kanvas\Souk\Payments\Actions\BuildPaymentFailureSummaryAction;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailureSummaryFilter;
use Kanvas\Souk\Payments\Support\PaymentFailureAccess;

class PaymentFailureSummaryQuery
{
    use ResolvesActingContext;

    public function __invoke(mixed $rootValue, array $args): array
    {
        $ctx = $this->actingContext();

        PaymentFailureAccess::assert($ctx->user, $ctx->company);

        $orderType = isset($args['order_type_id'])
            ? OrderTypes::getById((int) $args['order_type_id'], $ctx->app)
            : null;

        return new BuildPaymentFailureSummaryAction(
            new PaymentFailureSummaryFilter(
                app: $ctx->app,
                company: $ctx->company,
                from: Carbon::parse($args['from'])->startOfDay(),
                to: Carbon::parse($args['to'])->endOfDay(),
                orderType: $orderType,
                processor: $args['processor'] ?? null,
            ),
        )->execute();
    }
}
