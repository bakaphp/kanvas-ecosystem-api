<?php

declare(strict_types=1);

namespace App\GraphQL\Workflow\Queries;

use App\GraphQL\Workflow\Concerns\HidesSecretValues;
use GraphQL\Type\Definition\ResolveInfo;
use Illuminate\Database\Eloquent\Model;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

class VisibleValuesQuery
{
    use HidesSecretValues;

    public function __invoke(
        Model $record,
        array $args,
        GraphQLContext $context,
        ResolveInfo $resolveInfo
    ): mixed {
        return $this->visibleValues($record->getAttribute($resolveInfo->fieldName));
    }
}
