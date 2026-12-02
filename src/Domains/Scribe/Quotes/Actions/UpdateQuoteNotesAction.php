<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Quotes\Actions;

use Kanvas\Scribe\Concerns\SetsDocumentNotes;
use Kanvas\Scribe\Ledger\Actions\Concerns\LocksDocumentRow;
use Kanvas\Scribe\Quotes\Exceptions\InvalidQuoteTransitionException;
use Kanvas\Scribe\Quotes\Models\Quote;

/**
 * Sets the notes of a draft quote (SetsDocumentNotes).
 *
 * A draft only: a sent quote is what the customer holds, and its `notes` are printed on it. The status is read
 * under the quote's row lock, so a draft sent by another request meanwhile is not written over.
 */
class UpdateQuoteNotesAction
{
    use LocksDocumentRow;
    use SetsDocumentNotes;

    /**
     * @param array{notes?: ?string, internal_notes?: ?string} $notes
     */
    public function __construct(
        protected readonly Quote $quote,
        protected readonly array $notes,
    ) {
    }

    public function execute(): Quote
    {
        return $this->withRowLocked($this->quote, function (): Quote {
            $quote = $this->quote;

            if (! $quote->status->isMutable()) {
                throw new InvalidQuoteTransitionException(
                    "Quote {$quote->getId()} is {$quote->status->value}: only a draft's notes can be changed."
                );
            }

            $this->setNotes($quote, $this->notes);
            $quote->saveOrFail();

            return $quote;
        });
    }
}
