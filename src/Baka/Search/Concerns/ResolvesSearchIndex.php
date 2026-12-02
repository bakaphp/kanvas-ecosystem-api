<?php

declare(strict_types=1);

namespace Baka\Search\Concerns;

use BadMethodCallException;
use Kanvas\Apps\Models\Apps;

/**
 * Names the search index of a model per app. For a model with `searchableDeleteRecord()` (every
 * `KanvasModelTrait` model has it).
 */
trait ResolvesSearchIndex
{
    /**
     * The app whose index the record lives in. Scout removes a deleted record through a bare instance that holds
     * only its key, so that one is read back, soft-deleted or not, before its app is taken; reading the app off
     * the bare instance would fall to whatever app the worker is bound to and leave the record in its real index.
     */
    protected function searchIndexApp(): Apps
    {
        try {
            $model = ! $this->searchableDeleteRecord() ? $this : $this->withTrashed()->find($this->id);
        } catch (BadMethodCallException) {
            $model = $this;
        }

        return $model->app ?? app(Apps::class);
    }

    /**
     * The index name under the Scout prefix: the one the app chose in `$appSetting` when it set one, else
     * `$default`.
     */
    protected function searchIndexName(string $appSetting, string $default): string
    {
        return config('scout.prefix') . ($this->searchIndexApp()->get($appSetting) ?? $default);
    }
}
