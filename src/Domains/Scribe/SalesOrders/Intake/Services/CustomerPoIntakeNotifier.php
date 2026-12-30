<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Services;

use Baka\Support\Money;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Kanvas\Companies\Models\Companies;
use Kanvas\Scribe\PdfIngest\Actions\RouteCustomerPoAction;
use Kanvas\Scribe\PdfIngest\Enums\PdfIngestStatusEnum;
use Kanvas\Scribe\PdfIngest\Models\PdfIngestLog;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\CustomerPoIntakeResult;
use Kanvas\Scribe\SalesOrders\Intake\Enums\CustomerPoConfigurationEnum;
use Kanvas\Scribe\SalesOrders\Intake\Notifications\CustomerPoIntakeNotification;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * Tells the PO mailbox's owner what became of a PO. Best-effort: the sales order or the flag is already on
 * record, so a mail that fails is reported, never thrown back at the inbound email.
 */
class CustomerPoIntakeNotifier
{
    public function intake(
        CustomerPoIntakeResult $result,
        Companies $seller,
        Users $recipient,
        ?string $from
    ): void {
        $salesOrder = $result->salesOrder;

        if ($salesOrder === null) {
            $this->send($recipient, new CustomerPoIntakeNotification(
                seller: $seller,
                kind: CustomerPoIntakeNotification::NEEDS_REVIEW,
                headline: 'A PO' . ($from !== null ? " from {$from}" : '') . ' needs your review',
                details: $result->problems,
            ));

            return;
        }

        $open = count($salesOrder->openDifferenceKeys());
        $customer = $salesOrder->customer?->name ?? 'a customer';
        $ours = $salesOrder->carriesOurPoNumber();
        $po = ($ours ? 'PO' : "PO {$salesOrder->customer_po_number}") . " from {$customer}";
        $headline = $result->outcome === CustomerPoIntakeResult::DUPLICATE
            ? "{$po} was already received as {$salesOrder->order_number}"
            : "New {$po}: {$salesOrder->order_number}";

        $this->send($recipient, new CustomerPoIntakeNotification(
            seller: $seller,
            kind: CustomerPoIntakeNotification::RECEIVED,
            headline: $headline,
            details: array_values(array_filter([
                $salesOrder->lines()->count() . ' lines, '
                    . Money::format($salesOrder->order_total, $salesOrder->currency) . '.',
                $open > 0
                    ? "{$open} things to settle before it can be confirmed."
                    : 'Every line matched: it is ready to confirm.',
                $ours ? 'The PO has no number of its own; it carries ours.' : null,
            ])),
            link: CustomerPoConfigurationEnum::reviewUrlFor($salesOrder),
        ));
    }

    /**
     * What the PO inbox did with one attachment, from its ingest log: a sales order made or already there, or why
     * nothing was made.
     */
    public function fromLog(PdfIngestLog $log, ?Users $recipient): void
    {
        if ($recipient === null) {
            return;
        }

        $salesOrder = $log->linked_entity_type === RouteCustomerPoAction::LINKED_ENTITY_TYPE
            ? SalesOrder::query()->whereKey($log->linked_entity_id)->where('companies_id', $log->companies_id)->first()
            : null;
        $outcome = match (true) {
            $salesOrder === null => CustomerPoIntakeResult::NEEDS_ATTENTION,
            $log->status === PdfIngestStatusEnum::IGNORED_DUPLICATE => CustomerPoIntakeResult::DUPLICATE,
            default => CustomerPoIntakeResult::CREATED,
        };

        $seller = Companies::getById((int) $log->companies_id);
        $attachment = "The file is attached to the inbox log #{$log->id}.";
        $others = (array) ($log->inbound_metadata[RouteCustomerPoAction::OTHER_ORDERS] ?? []);
        $hasIndividualProblems = array_any($others, static fn (array $entry): bool => isset($entry['problems']));
        if ($salesOrder !== null || ! $hasIndividualProblems) {
            $this->intake(
                new CustomerPoIntakeResult(
                    outcome: $outcome,
                    salesOrder: $salesOrder,
                    problems: array_values(array_filter([$log->rejected_reason, $attachment])),
                ),
                $seller,
                $recipient,
                $log->from_email,
            );
        }

        foreach ($others as $other) {
            if (isset($other['problems'])) {
                $number = $other['po_number'] ?? null;
                $this->intake(
                    new CustomerPoIntakeResult(
                        outcome: $other['outcome'],
                        problems: array_values(array_filter([
                            $number === null ? null : "PO {$number}",
                            ...$other['problems'],
                            $attachment,
                        ])),
                    ),
                    $seller,
                    $recipient,
                    $log->from_email,
                );

                continue;
            }

            $order = SalesOrder::query()
                ->whereKey($other['sales_order_id'])
                ->where('companies_id', $log->companies_id)
                ->first();

            if ($order !== null) {
                $this->intake(
                    new CustomerPoIntakeResult(outcome: $other['outcome'], salesOrder: $order),
                    $seller,
                    $recipient,
                    $log->from_email,
                );
            }
        }
    }

    public function quoteFailed(SalesOrder $salesOrder, string $error): void
    {
        $recipient = $this->recipientOf($salesOrder);

        if ($recipient === null) {
            return;
        }

        $orderLinked = $salesOrder->order_id !== null;

        $this->send($recipient, new CustomerPoIntakeNotification(
            seller: $salesOrder->company,
            kind: CustomerPoIntakeNotification::QUOTE_FAILED,
            headline: $orderLinked
                ? "The quote for {$salesOrder->order_number} was not sent"
                : "The order for {$salesOrder->order_number} was not completed",
            details: [
                $error,
                $orderLinked
                    ? 'The client order exists; once the cause is fixed, the quote can be sent again.'
                    : 'The client order was not made or not linked, and nothing reached the ERP; '
                        . 'once the cause is fixed, send it again.',
            ],
            link: CustomerPoConfigurationEnum::reviewUrlFor($salesOrder),
        ));
    }

    private function recipientOf(SalesOrder $salesOrder): ?Users
    {
        $userId = (int) ($salesOrder->intakeRecord()['notify_users_id'] ?? 0);

        return ($userId > 0 ? Users::query()->whereKey($userId)->first() : null) ?? $salesOrder->company?->user;
    }

    private function send(Users $recipient, CustomerPoIntakeNotification $notification): void
    {
        try {
            NotificationFacade::send([$recipient], $notification);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
