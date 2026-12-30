<?php

declare(strict_types=1);

namespace Tests\Guild\Concerns;

use Illuminate\Support\Facades\DB;
use Kanvas\Guild\Leads\Models\Lead;

trait RemovesLeadChannels
{
    /** Hard delete: a soft-deleted default channel is found again and restored on the next write. */
    protected function removeChannels(Lead $lead): void
    {
        DB::connection('social')
            ->table('channels')
            ->where('entity_namespace', Lead::class)
            ->where('entity_id', (string) $lead->getId())
            ->delete();
    }
}
