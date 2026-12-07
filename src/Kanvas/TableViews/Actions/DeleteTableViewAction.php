<?php

declare(strict_types=1);

namespace Kanvas\TableViews\Actions;

use Kanvas\TableViews\Models\TableView;
use Kanvas\Users\Models\Users;
use Nuwave\Lighthouse\Exceptions\AuthorizationException;

class DeleteTableViewAction
{
    public function __construct(
        protected readonly TableView $view,
        protected readonly Users $user,
    ) {
    }

    public function execute(): bool
    {
        if (! $this->view->canBeEditedBy($this->user)) {
            throw new AuthorizationException('You are not allowed to delete this view.');
        }

        return $this->view->softDelete();
    }
}
