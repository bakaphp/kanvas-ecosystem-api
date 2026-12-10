<?php

declare(strict_types=1);

namespace Kanvas\TableViews\Concerns;

use Kanvas\Exceptions\ValidationException;
use Kanvas\TableViews\DataTransferObject\TableView as TableViewData;
use Kanvas\TableViews\Enums\TableViewVisibilityEnum;
use Kanvas\TableViews\Models\TableView;
use Nuwave\Lighthouse\Exceptions\AuthorizationException;

trait ResolvesLockState
{
    protected function resolveLockState(TableViewData $data, ?TableView $existing = null): bool
    {
        $wasLocked = (bool) $existing?->is_locked;

        if ($data->visibility === TableViewVisibilityEnum::PRIVATE) {
            if ($data->isLocked) {
                throw new ValidationException('Only team views can be locked.');
            }

            return false;
        }

        $isLocked = $data->isLocked ?? $wasLocked;

        if ($isLocked !== $wasLocked && ! $data->user->isAdmin()) {
            throw new AuthorizationException('Only a company admin can lock or unlock a view.');
        }

        return $isLocked;
    }
}
