<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Concerns;

use Baka\Traits\DynamicSearchableTrait;
use Baka\Users\Contracts\UserInterface;
use Kanvas\Apps\Models\Apps;

/**
 * Search for a Scribe document: its own index per app, and results kept to the app and, for anyone but the app
 * owner, to their current company. `@search` reads straight from the engine and skips every query scope, so
 * `search()` is the only place the tenant is enforced.
 */
trait IsSearchableDocument
{
    use DynamicSearchableTrait {
        search as public traitSearch;
    }

    /** The document's name inside its index name, e.g. `invoice` for `scribe_invoice_index`. */
    abstract protected static function searchIndexSlug(): string;

    /** The fields a text search matches. Typesense refuses a search that names none. */
    abstract protected static function searchQueryBy(): string;

    public function searchableAs(): string
    {
        $model = ! $this->searchableDeleteRecord() ? $this : $this->withTrashed()->find($this->id);
        $app = $model->app ?? app(Apps::class);
        $slug = static::searchIndexSlug();
        $customIndex = $app->get("app_custom_scribe_{$slug}_index") ?? null;

        return config('scout.prefix') . ($customIndex ?? "scribe_{$slug}_index");
    }

    public function shouldBeSearchable(): bool
    {
        return ! $this->isDeleted();
    }

    public static function search($query = '', $callback = null)
    {
        $app = app(Apps::class);
        $searchQuery = self::traitSearch($query, $callback)->where('apps_id', $app->getId());

        $user = auth()->user();
        if ($user instanceof UserInterface && ! $user->isAppOwner()) {
            $searchQuery->where('companies_id', $user->getCurrentCompany()->getId());
        }

        if ($searchQuery->model->isTypesense()) {
            $searchQuery->options(['query_by' => static::searchQueryBy()]);
        }

        return $searchQuery;
    }
}
