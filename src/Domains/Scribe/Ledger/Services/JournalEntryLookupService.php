<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Ledger\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Kanvas\Scribe\Ledger\Enums\JournalEntryStatusEnum;
use Kanvas\Scribe\Ledger\Models\JournalEntry;

class JournalEntryLookupService
{
    /**
     * The earliest posted, non-reversal entry of a source row: Void actions mirror the original Issue / Receive
     * entry. Use allPosted() when reversing a payment that posted entries for several documents.
     */
    public function findOriginalPosted(
        int $appsId,
        int $companiesId,
        string $sourceType,
        int $sourceId,
    ): ?JournalEntry {
        return $this->postedQuery(
            $appsId,
            $companiesId,
            [$sourceType],
            $sourceId
        )->first();
    }

    /**
     * Every posted, non-reversal entry of a source row, oldest first. A payment spread over several documents
     * posts one entry per document, all under the payment's id.
     *
     * @param list<string> $sourceTypes
     *
     * @return Collection<int, JournalEntry>
     */
    public function allPosted(
        int $appsId,
        int $companiesId,
        array $sourceTypes,
        int $sourceId,
    ): Collection {
        return $this->postedQuery(
            $appsId,
            $companiesId,
            $sourceTypes,
            $sourceId
        )->get();
    }

    /**
     * @param list<string> $sourceTypes
     *
     * @return Builder<JournalEntry>
     */
    private function postedQuery(
        int $appsId,
        int $companiesId,
        array $sourceTypes,
        int $sourceId
    ): Builder {
        return JournalEntry::query()
            ->where('apps_id', $appsId)
            ->where('companies_id', $companiesId)
            ->whereIn('source_type', $sourceTypes)
            ->where('source_id', $sourceId)
            ->where('status', JournalEntryStatusEnum::POSTED->value)
            ->whereNull('is_reversal_of')
            ->orderBy('id');
    }
}
