<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Quotes\Actions;

use Baka\Support\Money;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\Quotes\Enums\QuoteStatusEnum;
use Kanvas\Scribe\Quotes\Exceptions\InvalidQuoteTransitionException;
use Kanvas\Scribe\Quotes\Models\Quote;
use Kanvas\Scribe\Quotes\Models\QuoteLine;
use Kanvas\Scribe\Quotes\Services\QuoteStateMachineService;
use Kanvas\Scribe\SalesOrders\Actions\RegisterCustomerPoAction;
use Kanvas\Scribe\SalesOrders\DataTransferObject\SalesOrder as SalesOrderData;
use Kanvas\Scribe\SalesOrders\DataTransferObject\SalesOrderLine as SalesOrderLineData;
use Kanvas\Scribe\SalesOrders\Enums\PoSourceEnum;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Kanvas\Scribe\SalesOrders\Services\SalesOrderValidityService;
use Kanvas\Users\Models\Users;

/**
 * An accepted quote that sells stocked products becomes a sales order: the goods have to be set aside and
 * delivered, which an invoice alone does not do. From here it is the flow a customer PO follows: a person
 * confirms it and the order is made (CreateClientOrderFromSalesOrderAction).
 *
 * The sales order arrives reviewed with nothing open, since it is our own quote line for line, and with the
 * commitment valid, since the acceptance is on record. Its number for the customer is the quote's, so the same
 * quote cannot be registered twice; asked again, it answers with the sales order it already became.
 */
class ConvertQuoteToSalesOrderAction
{
    public const string REVIEW_SOURCE = 'accepted_quote';

    public function __construct(
        public readonly Quote $quote,
        public readonly Users $user,
        protected readonly QuoteStateMachineService $stateMachine = new QuoteStateMachineService(),
    ) {
    }

    public function execute(): SalesOrder
    {
        $quote = $this->quote;
        $already = $quote->salesOrder;

        if ($already !== null) {
            return $already;
        }

        $this->stateMachine->assertTransition($quote, QuoteStatusEnum::CONVERTED);

        if ($quote->isBilledBySchedule()) {
            throw new InvalidQuoteTransitionException(
                "Quote {$quote->quote_number} is billed by its SOW payment schedule, not shipped as an order."
            );
        }

        $lines = $this->lines($quote);
        $stocked = array_any(
            $lines,
            static fn (SalesOrderLineData $line): bool => $line->inventory_variant_id !== null
        );

        if (! $stocked) {
            throw new ValidationException(
                "Quote {$quote->quote_number} sells no stocked product: convert it to an invoice instead."
            );
        }

        $customer = $quote->customer ?? throw new ValidationException(
            "Quote {$quote->quote_number} has no customer organization to register a sales order for."
        );

        return DB::connection('accounting')->transaction(function () use ($quote, $customer, $lines): SalesOrder {
            $order = new RegisterCustomerPoAction(new SalesOrderData(
                app: $quote->app,
                company: $quote->company,
                user: $this->user,
                customer: $customer,
                po_source: PoSourceEnum::ACCEPTED_QUOTE,
                currency: $quote->currency,
                lines: $lines,
                quote: $quote,
                customer_po_number: $quote->quote_number,
                customer_po_date: $quote->accepted_at ?? Carbon::now(),
                signature_checklist: [SalesOrderValidityService::AUTHORIZED_SIGNER => true],
                notes: $quote->notes,
            ))->execute();

            $order->review = ['source' => self::REVIEW_SOURCE, 'agreement' => [], 'differences' => []];
            $order->reviewed_at = Carbon::now();
            $order->saveOrFail();

            $quote->status = QuoteStatusEnum::CONVERTED;
            $quote->save();

            return $order;
        });
    }

    /**
     * Only a product of this seller's catalog is kept (Quote::catalogVariantIds): a line naming anything else is
     * a service on the sales order, and never reaches the order.
     *
     * @return list<SalesOrderLineData>
     */
    private function lines(Quote $quote): array
    {
        $sellers = $quote->catalogVariantIds();

        return $quote->lines
            ->map(function (QuoteLine $line) use ($sellers): SalesOrderLineData {
                $variantId = $line->catalogVariantId();

                return $this->line($line, in_array($variantId, $sellers, true) ? $variantId : null);
            })
            ->all();
    }

    /**
     * What the customer accepted to pay per unit, discount taken off. Tax is not a sales order's: the invoice
     * made from the quote carries it.
     */
    private function line(QuoteLine $line, ?int $variantId): SalesOrderLineData
    {
        $quantity = (float) $line->quantity;
        $net = Money::of($line->unit_price_native)
            ->multipliedBy(Money::of($quantity))
            ->minus(Money::of($line->discount_amount_native));

        return new SalesOrderLineData(
            description: (string) $line->description,
            quantity: $quantity,
            unit_price: $quantity > 0
                ? $net->dividedBy(Money::of($quantity), 6, RoundingMode::HalfUp)->toFloat()
                : (float) $line->unit_price_native,
            sku: $line->sku,
            inventory_variant_id: $variantId,
        );
    }
}
