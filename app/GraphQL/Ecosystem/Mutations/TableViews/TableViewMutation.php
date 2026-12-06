<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Mutations\TableViews;

use App\GraphQL\Concerns\ActingContext;
use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\TableViews\Actions\CreateTableViewAction;
use Kanvas\TableViews\Actions\DeleteTableViewAction;
use Kanvas\TableViews\Actions\ReorderTableViewsAction;
use Kanvas\TableViews\Actions\UpdateTableViewAction;
use Kanvas\TableViews\DataTransferObject\TableView as TableViewData;
use Kanvas\TableViews\Models\TableView;

class TableViewMutation
{
    use ResolvesActingContext;

    public function create(mixed $rootValue, array $request): TableView
    {
        $ctx = $this->actingContext();

        return new CreateTableViewAction(
            TableViewData::from(
                $ctx->app,
                $ctx->user,
                $ctx->company,
                $request['input']
            ),
        )->execute();
    }

    public function update(mixed $rootValue, array $request): TableView
    {
        $ctx = $this->actingContext();

        return new UpdateTableViewAction(
            $this->findVisible($ctx, (int) $request['id']),
            TableViewData::from(
                $ctx->app,
                $ctx->user,
                $ctx->company,
                $request['input']
            ),
        )->execute();
    }

    public function delete(mixed $rootValue, array $request): bool
    {
        $ctx = $this->actingContext();

        return new DeleteTableViewAction(
            $this->findVisible($ctx, (int) $request['id']),
            $ctx->user,
        )->execute();
    }

    public function reorder(mixed $rootValue, array $request): bool
    {
        $ctx = $this->actingContext();

        return new ReorderTableViewsAction(
            app: $ctx->app,
            company: $ctx->company,
            user: $ctx->user,
            entity: (string) $request['entity'],
            ids: $request['ids'],
        )->execute();
    }

    private function findVisible(ActingContext $ctx, int $id): TableView
    {
        return TableView::ofCompany($ctx->app, $ctx->company)
            ->where('id', $id)
            ->visibleTo($ctx->user)
            ->first()
            ?? throw new ModelNotFoundException("No table view found with ID {$id}.");
    }
}
