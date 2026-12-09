<?php

declare(strict_types=1);

namespace Kanvas\TableViews\Actions;

use Kanvas\TableViews\Concerns\ResolvesLockState;
use Kanvas\TableViews\DataTransferObject\TableView as TableViewData;
use Kanvas\TableViews\Models\TableView;

class CreateTableViewAction
{
    use ResolvesLockState;

    public function __construct(
        protected readonly TableViewData $data,
    ) {
    }

    public function execute(): TableView
    {
        $isLocked = $this->resolveLockState($this->data);
        $lastPosition = TableView::ofTable($this->data->app, $this->data->company, $this->data->entity)
            ->max('position');

        $view = new TableView();
        $view->apps_id = $this->data->app->getId();
        $view->companies_id = $this->data->company->getId();
        $view->users_id = $this->data->user->getId();
        $view->entity = $this->data->entity;
        $view->name = $this->data->name;
        $view->filters = $this->data->filters;
        $view->sort = $this->data->sort;
        $view->columns = $this->data->columns;
        $view->visibility = $this->data->visibility->value;
        $view->position = $lastPosition === null ? 0 : (int) $lastPosition + 1;
        $view->is_locked = $isLocked;
        $view->saveOrFail();

        return $view;
    }
}
