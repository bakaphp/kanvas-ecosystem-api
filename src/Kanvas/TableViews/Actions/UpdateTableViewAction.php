<?php

declare(strict_types=1);

namespace Kanvas\TableViews\Actions;

use Kanvas\Exceptions\ValidationException;
use Kanvas\TableViews\Concerns\ResolvesLockState;
use Kanvas\TableViews\DataTransferObject\TableView as TableViewData;
use Kanvas\TableViews\Models\TableView;
use Nuwave\Lighthouse\Exceptions\AuthorizationException;

class UpdateTableViewAction
{
    use ResolvesLockState;

    public function __construct(
        protected readonly TableView $view,
        protected readonly TableViewData $data,
    ) {
    }

    public function execute(): TableView
    {
        if (! $this->view->canBeEditedBy($this->data->user)) {
            throw new AuthorizationException('You are not allowed to edit this view.');
        }

        if ($this->data->entity !== $this->view->entity) {
            throw new ValidationException('A table view cannot move to another table.');
        }

        $visibilityChanges = $this->data->visibility->value !== $this->view->visibility;

        if ($visibilityChanges && ! $this->view->isCreatedBy($this->data->user)) {
            throw new AuthorizationException('Only the creator of a view can change who sees it.');
        }

        $isLocked = $this->resolveLockState($this->data, $this->view);

        $this->view->name = $this->data->name;
        $this->view->filters = $this->data->filters;
        $this->view->sort = $this->data->sort;
        $this->view->columns = $this->data->columns;
        $this->view->visibility = $this->data->visibility->value;
        $this->view->is_locked = $isLocked;
        $this->view->saveOrFail();

        return $this->view;
    }
}
