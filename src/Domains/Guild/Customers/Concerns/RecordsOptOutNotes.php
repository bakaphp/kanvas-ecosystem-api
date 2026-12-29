<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Concerns;

use Baka\Support\Str;
use Kanvas\Guild\Customers\Actions\RecordPeopleNoteAction;
use Kanvas\Guild\Customers\Services\ConsentKeywordService;
use Kanvas\Guild\Leads\Actions\RecordLeadNoteAction;
use Throwable;

/**
 * For an action holding `$people`, `$lead` and `$reason`.
 */
trait RecordsOptOutNotes
{
    /** Best-effort: a note that fails must not undo or hide the opt-out. */
    private function recordOptOutNotes(string $body): void
    {
        try {
            new RecordPeopleNoteAction($this->people)->execute($body, 'opt-out');

            if ($this->lead !== null) {
                new RecordLeadNoteAction($this->lead)->execute($body, 'opt-out');
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The reason as it goes into the audit trail. Clamped here rather than only at the inbound
     * boundary because every caller writes to it; `stop_contact` passes whatever the model wrote.
     */
    private function storedReason(): ?string
    {
        return Str::trimToNull(Str::limit((string) $this->reason, ConsentKeywordService::MAX_REASON_LENGTH));
    }
}
