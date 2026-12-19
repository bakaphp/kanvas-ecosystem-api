<?php

declare(strict_types=1);

namespace App\GraphQL\Souk\Mutations\Shipping;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Souk\Shipping\FreeShipping\Actions\CreateFreeShippingRuleAction;
use Kanvas\Souk\Shipping\FreeShipping\Actions\DeleteFreeShippingRuleAction;
use Kanvas\Souk\Shipping\FreeShipping\Actions\UpdateFreeShippingRuleAction;
use Kanvas\Souk\Shipping\FreeShipping\DataTransferObject\FreeShippingRule as FreeShippingRuleData;
use Kanvas\Souk\Shipping\FreeShipping\Models\FreeShippingRule;

class FreeShippingRuleMutation
{
    use ResolvesActingContext;

    public function create(mixed $rootValue, array $request): FreeShippingRule
    {
        $ctx = $this->actingContext();

        return new CreateFreeShippingRuleAction(
            FreeShippingRuleData::from(
                $ctx->app,
                $ctx->user,
                $ctx->company,
                $request['input']
            ),
        )->execute();
    }

    public function update(mixed $rootValue, array $request): FreeShippingRule
    {
        $ctx = $this->actingContext();

        $rule = FreeShippingRule::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app);

        return new UpdateFreeShippingRuleAction(
            $rule,
            FreeShippingRuleData::forUpdate(
                $rule,
                $ctx->app,
                $ctx->company,
                $ctx->user,
                $request['input']
            ),
        )->execute();
    }

    public function delete(mixed $rootValue, array $request): bool
    {
        $ctx = $this->actingContext();

        $rule = FreeShippingRule::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app);

        return new DeleteFreeShippingRuleAction($rule)->execute();
    }
}
