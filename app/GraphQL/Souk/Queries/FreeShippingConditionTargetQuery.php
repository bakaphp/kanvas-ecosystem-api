<?php

declare(strict_types=1);

namespace App\GraphQL\Souk\Queries;

use App\GraphQL\Concerns\ResolvesActingContext;
use App\GraphQL\Souk\Loaders\FreeShippingConditionTargetLoader;
use GraphQL\Deferred;
use Kanvas\Souk\Shipping\FreeShipping\Enums\FreeShippingConditionTypeEnum;
use Kanvas\Souk\Shipping\FreeShipping\Models\FreeShippingRuleCondition;
use Nuwave\Lighthouse\Execution\BatchLoader\BatchLoaderRegistry;
use Nuwave\Lighthouse\Execution\ResolveInfo;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

class FreeShippingConditionTargetQuery
{
    use ResolvesActingContext;

    public function target(
        FreeShippingRuleCondition $condition,
        array $args,
        GraphQLContext $context,
        ResolveInfo $info,
    ): ?Deferred {
        if (FreeShippingConditionTypeEnum::from($condition->type)->targetModel() === null) {
            return null;
        }

        $appId = $this->actingContext()->app->getId();

        return BatchLoaderRegistry::instance(
            $info->path,
            static fn (): FreeShippingConditionTargetLoader => new FreeShippingConditionTargetLoader($appId)
        )->load($condition);
    }
}
