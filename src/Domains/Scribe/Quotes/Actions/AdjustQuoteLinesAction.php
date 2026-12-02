<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Quotes\Actions;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\Quotes\DataTransferObject\Quote as QuoteData;
use Kanvas\Scribe\Quotes\DataTransferObject\QuoteLine as QuoteLineData;
use Kanvas\Scribe\Quotes\Models\Quote;
use Kanvas\Scribe\Support\DataTransferObject\DocumentLineChange;
use Kanvas\Scribe\Support\Services\DocumentLineChangeService;
use Kanvas\Users\Models\Users;

/**
 * A person adds a line, changes a quantity, a price or a tax rate, or removes a line on a quote that is not
 * accepted yet. A quote is never rewritten: the changes become its next revision (CreateQuoteRevisionAction),
 * a draft that supersedes it, so a customer holding the sent quote is never shown one that changed under them.
 * The revision is sent again like any other.
 *
 * The changes land together or not at all (DocumentLineChangeService), and their history rides on the
 * quote's metadata, so each revision carries every change made before it.
 */
class AdjustQuoteLinesAction
{
    /**
     * @param list<DocumentLineChange> $changes
     */
    public function __construct(
        protected readonly Quote $quote,
        protected readonly Users $user,
        protected readonly array $changes,
        protected readonly ?string $reason = null,
    ) {
    }

    public function execute(): Quote
    {
        $quote = $this->quote;
        $service = new DocumentLineChangeService(
            lineClass: QuoteLineData::class,
            document: 'quote',
            app: $quote->app,
            company: $quote->company,
            customer: $quote->customer,
        );

        [$lines, $applied] = $service->apply($quote->lines, $this->changes);

        if ($lines === []) {
            throw new ValidationException('A quote needs at least one line: reject it instead.');
        }

        return new CreateQuoteRevisionAction(
            originalQuote: $quote,
            newRevisionData: QuoteData::forRevision(
                $quote,
                $lines,
                DocumentLineChangeService::history(
                    $quote->metadata,
                    $applied,
                    $this->user,
                    $this->reason
                )
            ),
            user: $this->user,
        )->execute();
    }
}
