<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Types;

use Kanvas\TableViews\Models\TableView;

class TableViewType
{
    public function canEdit(TableView $view, array $request): bool
    {
        return $view->canBeEditedBy(auth()->user());
    }

    public function canLock(TableView $view, array $request): bool
    {
        return $view->canBeLockedBy(auth()->user());
    }
}
