<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Accounting;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Scribe\SalesOrders\Actions\ResolveSalesOrderDifferencesAction;
use Kanvas\Scribe\SalesOrders\Enums\DifferencePriceEnum;
use Kanvas\Scribe\SalesOrders\Enums\DifferenceSourceEnum;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoReviewService;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolProperty;
use Override;

/** Records how one difference found in a sales order's review was clarified with the customer. */
#[AgentTool(name: 'Resolve PO Difference', category: 'accounting')]
class ResolvePoDifferenceTool extends AbstractCustomerOrderTool
{
    private const string EVERY_STOCK_KEY = 'all_stock';

    protected string $name = 'resolve_po_difference';

    protected ?string $description = 'Records, in the person\'s words, how one difference found by review_customer_po '
        . 'was clarified with the customer (for example "customer confirmed FOB by email on 20 Nov"). For an order '
        . 'that came through the PO intake (compared with our catalog and prices, no quote), the person\'s own '
        . 'decision on a price or quantity is the answer (for example "billed at our price"). On such an order still '
        . 'received, a line_N_unit_price key also takes price: "customer" bills the line at the price the customer '
        . 'asked and adds up the order again, "ours" keeps our price; without it the line keeps our price whatever '
        . 'the resolution says. When the person accepts to go on despite missing stock, the key all_stock records that '
        . 'answer on every open line_N_stock at once. Use the key the review returned. Only record what the person '
        . 'actually reports: never invent one.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'order_number',
                type: PropertyType::STRING,
                description: 'The sales order number, e.g. SO-000012.',
                required: true,
            ),
            new ToolProperty(
                name: 'key',
                type: PropertyType::STRING,
                description: 'The key of the difference, as review_customer_po or the order\'s open_differences '
                    . 'lists it, or all_stock for every open stock difference.',
                required: true,
            ),
            new ToolProperty(
                name: 'resolution',
                type: PropertyType::STRING,
                description: 'How it was clarified with the customer, or what the person decided. May be left out '
                    . 'when price is given.',
                required: false,
            ),
            new ToolProperty(
                name: 'source',
                type: PropertyType::STRING,
                description: 'review (the default) for a difference of review_customer_po, documents for one of '
                    . 'check_shipping_documents.',
                required: false,
            ),
            new ToolProperty(
                name: 'price',
                type: PropertyType::STRING,
                description: 'For a line_N_unit_price key of a PO from the intake: customer or ours, as the person '
                    . 'decided.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        string $order_number,
        string $key,
        ?string $resolution = null,
        ?string $source = null,
        ?string $price = null,
    ): array {
        $differenceSource = DifferenceSourceEnum::tryFrom(
            strtolower(trim($source ?? DifferenceSourceEnum::REVIEW->value))
        );

        if ($differenceSource === null) {
            return [
                'resolved' => false,
                'reason' => 'unknown_source',
                'message' => 'The source has to be review or documents.',
            ];
        }

        $priceAnswer = DifferencePriceEnum::tryFrom(strtolower(trim($price ?? '')));

        if ($price !== null && trim($price) !== '' && $priceAnswer === null) {
            return [
                'resolved' => false,
                'reason' => 'unknown_price',
                'message' => 'The price has to be customer or ours.',
            ];
        }

        return $this->actOn(
            $order_number,
            'resolved',
            static fn (SalesOrder $order): SalesOrder => new ResolveSalesOrderDifferencesAction(
                order: $order,
                keys: self::keysFor($order, $key),
                resolution: $resolution,
                source: $differenceSource,
                price: $priceAnswer,
            )->execute()
        );
    }

    /**
     * @return list<string>
     */
    private static function keysFor(SalesOrder $order, string $key): array
    {
        if (trim($key) !== self::EVERY_STOCK_KEY) {
            return [$key];
        }

        $keys = array_values(array_filter($order->openDifferenceKeys(), CustomerPoReviewService::isStock(...)));

        // An empty list would answer every open difference, prices included.
        return $keys !== []
            ? $keys
            : throw new ValidationException("Sales order {$order->order_number} has no open stock difference.");
    }
}
