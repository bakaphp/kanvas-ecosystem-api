<?php

declare(strict_types=1);

namespace App\GraphQL\Scribe\Mutations\Payments;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Scribe\Invoices\Enums\ReversalReasonCodeEnum;
use Kanvas\Scribe\Payments\Actions\ReversePaymentAction;
use Kanvas\Scribe\Payments\Models\Payment;

class PaymentMutation
{
    use ResolvesActingContext;

    public function reverse(mixed $rootValue, array $request): Payment
    {
        $ctx = $this->actingContext();

        /** @var Payment $payment */
        $payment = Payment::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app);

        return new ReversePaymentAction(
            payment: $payment,
            reason: (string) $request['reason'],
            user: $ctx->user,
            reasonCode: isset($request['reason_code'])
                ? ReversalReasonCodeEnum::from((string) $request['reason_code'])
                : ReversalReasonCodeEnum::OTHER,
        )->execute();
    }
}
