<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Concerns;

use Kanvas\Apps\Models\Apps;
use Kanvas\Search\Concerns\SearchesWithinTenant;

/**
 * A Scribe document in search: its own index per app, named after the document. The tenant scope of the search
 * itself is the platform's (`SearchesWithinTenant`); a document names the fields a text search matches by
 * defining `searchQueryBy()`.
 */
trait IsSearchableDocument
{
    use SearchesWithinTenant;

    /** The document's name inside its index name, e.g. `invoice` for `scribe_invoice_index`. */
    abstract protected static function searchIndexSlug(): string;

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
}
