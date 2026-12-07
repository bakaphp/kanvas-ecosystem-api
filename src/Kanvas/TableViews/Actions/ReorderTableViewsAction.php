<?php

declare(strict_types=1);

namespace Kanvas\TableViews\Actions;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Illuminate\Support\Facades\DB;
use Kanvas\TableViews\Models\TableView;
use Kanvas\Users\Models\Users;

class ReorderTableViewsAction
{
    public function __construct(
        protected readonly AppInterface $app,
        protected readonly CompanyInterface $company,
        protected readonly Users $user,
        protected readonly string $entity,
        protected readonly array $ids,
    ) {
    }

    public function execute(): bool
    {
        $ids = array_values(array_unique(array_map('intval', $this->ids)));

        $movable = TableView::ofTable($this->app, $this->company, $this->entity)
            ->visibleTo($this->user)
            ->whereIn('id', $ids)
            ->get()
            ->filter(fn (TableView $view) => $view->canBeEditedBy($this->user))
            ->keyBy('id');

        $moved = collect($ids)->map(fn (int $id) => $movable->get($id))->filter()->values();
        $slots = $moved->pluck('position')->sort()->values();

        DB::connection('ecosystem')->transaction(function () use ($moved, $slots) {
            foreach ($moved as $index => $view) {
                $view->position = $slots[$index];
                $view->saveOrFail();
            }
        });

        return true;
    }
}
