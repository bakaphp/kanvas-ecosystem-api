<?php

declare(strict_types=1);

namespace App\GraphQL\Scribe\Mutations\PaymentTerms;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Scribe\PaymentTerms\Actions\CreatePaymentTermAction;
use Kanvas\Scribe\PaymentTerms\Actions\UpdatePaymentTermAction;
use Kanvas\Scribe\PaymentTerms\DataTransferObject\PaymentTerm as PaymentTermData;
use Kanvas\Scribe\PaymentTerms\Models\PaymentTerm;

class PaymentTermMutation
{
    use ResolvesActingContext;

    public function create(mixed $rootValue, array $request): PaymentTerm
    {
        $ctx = $this->actingContext();
        $input = $request['input'];

        return new CreatePaymentTermAction(
            data: new PaymentTermData(
                app: $ctx->app,
                company: $ctx->company,
                name: (string) $input['name'],
                net_days: (int) $input['net_days'],
                discount_days: isset($input['discount_days']) ? (int) $input['discount_days'] : null,
                discount_pct: isset($input['discount_pct']) ? (float) $input['discount_pct'] : null,
                is_default: (bool) ($input['is_default'] ?? false),
                metadata: $input['metadata'] ?? null,
            ),
            user: $ctx->user,
        )->execute();
    }

    public function update(mixed $rootValue, array $request): PaymentTerm
    {
        $ctx = $this->actingContext();
        $input = $request['input'];

        /** @var PaymentTerm $term */
        $term = PaymentTerm::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app);

        return new UpdatePaymentTermAction(
            paymentTerm: $term,
            data: new PaymentTermData(
                app: $ctx->app,
                company: $ctx->company,
                name: (string) $input['name'],
                net_days: (int) $input['net_days'],
                discount_days: isset($input['discount_days']) ? (int) $input['discount_days'] : null,
                discount_pct: isset($input['discount_pct']) ? (float) $input['discount_pct'] : null,
                is_default: (bool) ($input['is_default'] ?? false),
                metadata: $input['metadata'] ?? null,
            ),
            user: $ctx->user,
        )->execute();
    }
}
