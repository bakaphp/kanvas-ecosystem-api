<?php

declare(strict_types=1);

namespace Kanvas\Communication\Messages\Concerns;

use Illuminate\Database\Eloquent\Relations\MorphMany;
use Kanvas\Communication\Messages\Models\Request;

/**
 * For a record messages are sent about (an invoice, a quote): the sends that named it in their
 * `Tracking`, and through them what became of each.
 */
trait HasCommunicationRequests
{
    public function communicationRequests(): MorphMany
    {
        return $this->morphMany(Request::class, 'entity', 'entity_type', 'entity_id');
    }
}
