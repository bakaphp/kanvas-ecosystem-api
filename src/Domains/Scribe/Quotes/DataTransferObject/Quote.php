<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Quotes\DataTransferObject;

use Baka\Contracts\AppInterface;
use Baka\Contracts\BillableInterface;
use Baka\Contracts\CompanyInterface;
use Illuminate\Support\Carbon;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Scribe\Ledger\Enums\JournalEntryOriginEnum;
use Kanvas\Scribe\Quotes\Models\Quote as QuoteModel;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

/**
 * Typed payload CreateQuoteAction consumes.
 *
 * @property DataCollection<QuoteLine> $lines
 */
class Quote extends Data
{
    public function __construct(
        public readonly AppInterface $app,
        public readonly CompanyInterface $company,
        public readonly ?BillableInterface $billable,
        /** @var DataCollection<QuoteLine> */
        public readonly DataCollection $lines,
        public readonly string $currency,
        public readonly float $fx_rate_to_base,
        public readonly ?string $quote_number = null,
        public readonly ?Carbon $issued_date = null,
        public readonly ?Carbon $valid_until = null,
        public readonly ?string $notes = null,
        public readonly ?string $internal_notes = null,
        public readonly ?string $terms = null,
        public readonly ?array $regional_compliance = null,
        public readonly ?array $metadata = null,
        public readonly string $tax_calculation_mode = 'exclusive',
        public readonly string $source = 'kanvas',
        public readonly ?string $external_id = null,
        public readonly ?string $external_url = null,
        public readonly JournalEntryOriginEnum $origin = JournalEntryOriginEnum::KANVAS,
        public readonly ?int $parent_quote_id = null,
        public readonly int $revision_number = 1,
        /**
         * The human at the customer Organization the quote was addressed to (e.g. "Attn: John Doe").
         * The legal customer is still `$billable` (always an Organization); this is the recipient.
         * Optional — quotes that go to an organization mailbox / no specific person leave it null.
         */
        public readonly ?People $contact = null,
    ) {
    }

    /**
     * The quote as it stands with its lines replaced, for its next revision: the same customer, terms and
     * dates. The counterpart of Invoice::forUpdate(). The ids of an outside system stay with the quote they
     * named.
     *
     * @param list<QuoteLine> $lines
     * @param array<string, mixed> $metadata
     */
    public static function forRevision(QuoteModel $quote, array $lines, array $metadata): self
    {
        return new self(
            app: $quote->app,
            company: $quote->company,
            billable: $quote->customer,
            lines: new DataCollection(QuoteLine::class, $lines),
            currency: $quote->currency,
            fx_rate_to_base: (float) $quote->fx_rate_to_base,
            issued_date: $quote->issued_date,
            valid_until: $quote->valid_until,
            notes: $quote->notes,
            internal_notes: $quote->internal_notes,
            terms: $quote->terms,
            regional_compliance: $quote->regional_compliance,
            metadata: $metadata,
            tax_calculation_mode: $quote->tax_calculation_mode,
            contact: $quote->contact,
        );
    }
}
