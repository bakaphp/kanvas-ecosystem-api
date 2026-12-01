<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Concerns;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

/**
 * Sets the two notes a quote or an invoice carries: `notes`, which the customer reads on the document, and
 * `internal_notes`, which only staff see. Only the ones given change, and an empty one is cleared. Whether the
 * document may be written at all is the caller's rule.
 */
trait SetsDocumentNotes
{
    /**
     * @param array{notes?: ?string, internal_notes?: ?string} $notes
     */
    private function setNotes(Model $document, array $notes): void
    {
        foreach (Arr::only($notes, ['notes', 'internal_notes']) as $field => $text) {
            $document->{$field} = Str::trimToNull($text);
        }
    }
}
