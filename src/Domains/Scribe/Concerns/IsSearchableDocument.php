<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Concerns;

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
        $slug = static::searchIndexSlug();

        return $this->searchIndexName("app_custom_scribe_{$slug}_index", "scribe_{$slug}_index");
    }

    public function shouldBeSearchable(): bool
    {
        return ! $this->isDeleted();
    }
}
