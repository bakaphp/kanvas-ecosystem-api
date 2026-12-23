<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Actions;

use Baka\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\Ledger\Actions\Concerns\LocksDocumentRow;
use Kanvas\Scribe\SalesOrders\Enums\DifferencePriceEnum;
use Kanvas\Scribe\SalesOrders\Enums\DifferenceSourceEnum;
use Kanvas\Scribe\SalesOrders\Intake\Actions\Concerns\ChangesCustomerPoLines;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoReviewService;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;

/**
 * Records how differences found in a check of the order were clarified, one answer for all of them: the same
 * decision ("billed at our price") often settles every price on a PO. Named keys, or every open difference
 * when none is named. All of them are recorded or none is.
 *
 * On a PO read by the intake, a line with no product (`line_N_product`, `line_N_unreadable`) is not settled by
 * an answer: it needs a product or to be dropped (ResolveCustomerPoLineAction), or the order would be confirmed
 * with a line that cannot be ordered. Such a key is refused when named and left open when none is.
 *
 * Which price a line is billed at is `$price`, never the answer's text: it settles only the PO's price
 * differences and rewrites each line to match before the order total is added up again, so a price answered a
 * second time the other way takes the line with it.
 */
class ResolveSalesOrderDifferencesAction
{
    use ChangesCustomerPoLines;
    use LocksDocumentRow;

    /**
     * @param list<string> $keys empty for every open difference an answer can settle
     */
    public function __construct(
        protected readonly SalesOrder $order,
        protected readonly array $keys,
        protected readonly ?string $resolution,
        protected readonly DifferenceSourceEnum $source = DifferenceSourceEnum::REVIEW,
        protected readonly ?DifferencePriceEnum $price = null,
    ) {
    }

    public function execute(): SalesOrder
    {
        return $this->withRowLocked($this->order, function (): SalesOrder {
            $resolution = Str::trimToNull($this->resolution)
                ?? $this->price?->resolution()
                ?? throw new ValidationException('Write down how the difference was clarified.');

            if ($this->price !== null) {
                $this->assertPriceAnswerFits();
            }

            $column = $this->source->column();
            $check = (array) $this->order->{$column};
            $differences = $check['differences'] ?? [];
            $keys = $this->keys !== [] ? $this->keys : $this->openAnswerable();

            if ($keys === []) {
                throw new ValidationException(
                    "Sales order {$this->order->order_number} has no open difference an answer can settle."
                );
            }

            $known = array_column($differences, 'key');

            foreach ($keys as $key) {
                $index = array_search($key, $known, true);

                if ($index === false) {
                    throw new ValidationException(
                        "Sales order {$this->order->order_number} has no difference \"{$key}\"."
                    );
                }

                if ($this->needsAProduct($key)) {
                    throw new ValidationException(
                        "{$key} is a line with no product: say which product it is, or drop the line."
                    );
                }

                if ($this->price !== null && ! CustomerPoReviewService::isPrice($key)) {
                    throw new ValidationException("{$key} is not a price: a price answer settles prices only.");
                }

                $differences[$index]['resolution'] = $resolution;
            }

            $this->order->{$column} = [...$check, 'differences' => $differences];

            if ($this->price === null) {
                $this->order->saveOrFail();

                return $this->order;
            }

            $lines = $this->linesByPosition($this->order);

            foreach ($keys as $key) {
                $position = (int) CustomerPoReviewService::positionOf($key);
                $line = $lines->get($position)
                    ?? throw new ValidationException("Line {$position} is not on this PO.");

                match ($this->price) {
                    DifferencePriceEnum::CUSTOMER => $this->billAtTheCustomersPrice($line),
                    DifferencePriceEnum::OURS => $this->billAtOurPrice($line),
                };
            }

            $this->saveWithTotal($this->order);

            return $this->order;
        });
    }

    private function assertPriceAnswerFits(): void
    {
        if ($this->source !== DifferenceSourceEnum::REVIEW) {
            throw new ValidationException('A price answer settles the prices of a customer PO\'s review only.');
        }

        $this->assertInReview($this->order);
    }

    /**
     * @return list<string>
     */
    private function openAnswerable(): array
    {
        $open = $this->source === DifferenceSourceEnum::REVIEW
            ? $this->order->openDifferenceKeys()
            : $this->order->openDocumentsDifferenceKeys();

        // Going on despite missing stock is its own decision, so a blanket answer never takes it.
        return array_values(array_filter(
            $open,
            fn (string $key): bool => ! $this->needsAProduct($key)
                && ! CustomerPoReviewService::isStock($key)
                && ($this->price === null || CustomerPoReviewService::isPrice($key))
        ));
    }

    private function needsAProduct(string $key): bool
    {
        return $this->source === DifferenceSourceEnum::REVIEW
            && $this->order->reviewedByIntake()
            && CustomerPoReviewService::needsAProduct($key);
    }
}
