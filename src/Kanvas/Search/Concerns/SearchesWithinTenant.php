<?php

declare(strict_types=1);

namespace Kanvas\Search\Concerns;

use Baka\Traits\DynamicSearchableTrait;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Support\LocationContext;

/**
 * Keeps a model's search inside the tenant. `@search` reads straight from the engine and skips every query
 * scope (`fromApp`, `fromCompany`, a `@paginate` builder), so `search()` is the only place the app and the
 * company are enforced. The company is the one `LocationContext::searchCompany()` names: the location the
 * request works at, else the user's own, and none only for an app owner with no location.
 *
 * For a model indexed through `DynamicSearchableTrait`; use this trait in its place.
 */
trait SearchesWithinTenant
{
    use DynamicSearchableTrait {
        search as public traitSearch;
    }

    /**
     * The fields a text search matches. Typesense refuses a search that names none; null leaves the engine's own
     * default, which is right for Algolia and Meilisearch.
     */
    protected static function searchQueryBy(): ?string
    {
        return null;
    }

    public static function search($query = '', $callback = null)
    {
        $searchQuery = self::traitSearch(
            $query,
            $callback
        )->where('apps_id', app(Apps::class)->getId());

        $company = LocationContext::searchCompany(static::class, auth()->user());
        if ($company !== null) {
            $searchQuery->where('companies_id', $company->getId());
        }

        $queryBy = static::searchQueryBy();
        if ($queryBy !== null && $searchQuery->model->isTypesense()) {
            $searchQuery->options(['query_by' => $queryBy]);
        }

        return $searchQuery;
    }
}
