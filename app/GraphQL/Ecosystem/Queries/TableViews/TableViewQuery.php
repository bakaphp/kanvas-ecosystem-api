<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Queries\TableViews;

use App\GraphQL\Concerns\ResolvesActingContext;
use Illuminate\Database\Eloquent\Collection;
use Kanvas\TableViews\Models\TableView;

class TableViewQuery
{
    use ResolvesActingContext;

    public function list(mixed $rootValue, array $request): Collection
    {
        $ctx = $this->actingContext();

        return TableView::ofTable($ctx->app, $ctx->company, (string) $request['entity'])
            ->visibleTo($ctx->user)
            ->orderBy('position')
            ->orderBy('id')
            ->get();
    }
}
