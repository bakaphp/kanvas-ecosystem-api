<?php

declare(strict_types=1);

namespace App\GraphQL\ActionEngine\Builders\Tasks;

use GraphQL\Type\Definition\ResolveInfo;
use Illuminate\Database\Eloquent\Builder;
use Kanvas\ActionEngine\Tasks\Models\TaskListItem;
use Kanvas\Apps\Models\Apps;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

class TaskListItemBuilder
{
    /**
     * whereHas, not a join: the client's `where`/`orderBy` columns (id, name, weight, ...) arrive
     * unqualified, and a join makes them ambiguous against company_task_list.
     */
    public function getItems(
        mixed $root,
        array $args,
        GraphQLContext $context,
        ResolveInfo $resolveInfo
    ): Builder {
        $company = auth()->user()->getCurrentCompany();
        $app = app(Apps::class);

        return TaskListItem::query()->whereHas(
            'task',
            fn (Builder $query) => $query
                ->where('companies_id', $company->getId())
                ->where('apps_id', $app->getId())
                ->where('is_deleted', 0)
        );
    }
}
