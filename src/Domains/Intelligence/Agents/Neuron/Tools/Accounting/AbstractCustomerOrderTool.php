<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Accounting;

use Closure;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\FindsTenantRecordForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Scribe\Quotes\Models\Quote;
use Kanvas\Scribe\SalesOrders\Enums\SalesOrderStatusEnum;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoReviewService;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\TrackByInputs;
use Throwable;

/**
 * Shared shape of the tools that act on a sales order by its number: find it, run the action, and answer with the
 * order's summary and what has to happen next.
 */
abstract class AbstractCustomerOrderTool extends Tool
{
    use FindsTenantRecordForTool;
    use HasKanvasContext;
    use TrackByInputs;

    protected function salesOrderByNumber(string $orderNumber): ?SalesOrder
    {
        $order = $this->findTenantRecordOrNotFound(
            SalesOrder::class,
            'order_number',
            $orderNumber,
            'sales order'
        );

        return $order instanceof SalesOrder ? $order : null;
    }

    /**
     * @return Quote|array<string, mixed>|null the quote, null when no number was given, or the not-found answer
     */
    protected function quoteByNumber(?string $quoteNumber, string $doneKey): Quote|array|null
    {
        if ($quoteNumber === null) {
            return null;
        }

        $quote = $this->findTenantRecordOrNotFound(
            Quote::class,
            'quote_number',
            $quoteNumber,
            'quote'
        );

        return $quote instanceof Quote ? $quote : [
            $doneKey => false,
            'reason' => 'quote_not_found',
            'message' => "No quote numbered {$quoteNumber} for this company.",
        ];
    }

    /**
     * @param Closure(SalesOrder): SalesOrder $act
     *
     * @return array<string, mixed>
     */
    protected function actOn(string $orderNumber, string $doneKey, Closure $act): array
    {
        $order = $this->salesOrderByNumber($orderNumber);

        if ($order === null) {
            return $this->orderNotFound($orderNumber, $doneKey);
        }

        try {
            $order = $act($order);
        } catch (Throwable $e) {
            return [
                $doneKey => false,
                'order_number' => $order->order_number,
                'reason' => 'not_done',
                'message' => $e->getMessage(),
            ];
        }

        return [$doneKey => true] + $this->summary($order) + [
            'differences' => $this->differencesOf($order),
            'documents_differences' => $order->documentsDifferences(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function differencesOf(SalesOrder $order): array
    {
        return $order->reviewedByIntake()
            ? CustomerPoReviewService::forReader($order->differences())
            : $order->differences();
    }

    /**
     * @return array<string, mixed>
     */
    protected function orderNotFound(string $orderNumber, string $doneKey = 'found'): array
    {
        return [
            $doneKey => false,
            'reason' => 'sales_order_not_found',
            'message' => "No sales order numbered {$orderNumber} for this company.",
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function summary(SalesOrder $order): array
    {
        $open = $order->openDifferenceKeys();

        return [
            'sales_order_id' => $order->getId(),
            'order_number' => $order->order_number,
            'document_status' => $order->document_status->value,
            'po_source' => $order->po_source->value,
            'customer' => $order->customer?->name,
            'customer_organization_id' => $order->customer_organization_id,
            'compared_with' => $order->reviewedByIntake()
                ? 'our catalog and this customer\'s prices (it came through the PO intake: there is no quote)'
                : 'its quote',
            'customer_po_number' => $order->customer_po_number,
            'currency' => $order->currency,
            'order_total' => (float) $order->order_total,
            'open_differences' => $open,
            'open_documents_differences' => $order->openDocumentsDifferenceKeys(),
            'etd' => $order->etd?->toDateString(),
            'eta' => $order->eta?->toDateString(),
            'shipment' => $this->shipment($order),
            'next' => $this->nextStep($order, $open),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function shipment(SalesOrder $order): ?array
    {
        $shipment = $order->shipment;

        return $shipment === null ? null : [
            'bl_number' => $shipment->bl_number,
            'bl_date' => $shipment->bl_date->toDateString(),
            'invoice_due_date' => $shipment->due_date->toDateString(),
            'documents_package_due_on' => $shipment->documents_package_due_on?->toDateString(),
            'documents_package_sent' => $shipment->documents_package_sent_at !== null,
            'delivered_on' => $shipment->delivered_on?->toDateString(),
        ];
    }

    /**
     * @param list<string> $open
     */
    private function nextStep(SalesOrder $order, array $open): string
    {
        return match ($order->document_status) {
            SalesOrderStatusEnum::RECEIVED => match (true) {
                $order->reviewed_at === null => 'Review it against its quote with review_customer_po.',
                $open !== [] && $order->reviewedByIntake() => 'Settle each open difference on the person\'s word: '
                    . 'a price or quantity (line_N_unit_price, line_N_quantity) with resolve_po_difference, where '
                    . 'the person\'s own decision is an answer ("billed at our price"); a product (line_N_product, '
                    . 'line_N_unreadable) with resolve_customer_po_line. For stock (line_N_stock, with a number '
                    . 'after it once it changed) tell the person which lines are short and ask whether to go on; on '
                    . 'a yes, resolve_po_difference with the keys of the lines you named, separated by commas. For '
                    . 'file_reading ask the person to compare the client and the lines with the original file, and '
                    . 'resolve it only once they say they did.',
                $open !== [] => 'Clarify each open difference with the customer and record it with '
                    . 'resolve_po_difference.',
                default => 'Ready to confirm: confirm_customer_order once Operations has confirmed it is feasible.',
            },
            SalesOrderStatusEnum::CONFIRMED => $order->reviewedByIntake()
                ? 'Confirmed: the client\'s order and the ERP quote are made on their own; if the quote was refused, '
                    . 'send_customer_po_quote sends it again once the cause is fixed.'
                : 'Waiting for Operations: answer_customer_order accepts it with firm dates or returns it with a '
                    . 'reason.',
            SalesOrderStatusEnum::RETURNED => 'Operations returned it: renegotiate with the customer, correct the '
                . 'order with update_customer_order and review it again.',
            SalesOrderStatusEnum::ACCEPTED => $order->documents_checked_at === null
                ? 'Accepted with firm dates: cross-check the shipping documents with check_shipping_documents '
                    . 'before the bill of lading.'
                : 'Documents checked: once every difference is clarified, record the bill of lading with '
                    . 'record_shipment.',
            SalesOrderStatusEnum::SHIPPED => 'Shipped: send the documents package (mark_documents_package_sent), '
                . 'follow get_collection_plan, and confirm_delivery with the proof of delivery.',
            SalesOrderStatusEnum::DELIVERED => 'Delivered: close_customer_order once its invoice is paid.',
            default => 'Nothing more to do on this order in this step.',
        };
    }
}
